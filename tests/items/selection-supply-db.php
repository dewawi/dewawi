<?php

// Glycol deliveries with maintained supply data (included by inquiry-conversion-db.php with its list 09 machine and form): the
// glycol type, ready mixture or concentrate with the documented concentration and its basis, the container content and whether
// a quantity may be chosen are registered entries of the technical reference. They are imported with row and field checks,
// compared with the design medium (type, concentration and basis separately), documented, summarized and taken over. Codes and
// titles carry no meaning; the design medium of the machine never changes.
(function() use ($db,$check,$public,$medium,$offerOf,$equipmentSettings,$adminSite,$scope,$send,$take,$prices,$issues,$realHeader,$real,$option) {
	$m = 'ZZZ-MEDIA-2100';
	$import = function(array $rows) use ($db,$realHeader): array {
		technicalContext(50,500);
		$stream = fopen('php://temp','w+'); foreach(array_merge([$realHeader],$rows) as $row) fputcsv($stream,$row,';','"',''); rewind($stream);
		try { return (new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId(500)->importCsv($stream,';'); } finally { fclose($stream); }
	};
	// Eight-like delivery set of one alternatives group: ready mixtures documented by mass, without basis and by volume, a
	// concentrate, propylene glycol and an older delivery with the glycol type only (recommended like the first).
	$supplies = ['EG20' => ['Ethylenglykol 30 % 20 l','135.80','fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity'],
		'EG600' => ['Ethylenglykol 30 % 600 l','-1','fluid_supply:ethylene_glycol_water; fluid_ready:30; pack:600l'],
		'EGV' => ['Ethylenglykol 30 % 1000 l','2900','fluid_supply:ethylene_glycol_water; fluid_ready:30/volume; pack:1000l'],
		'EGK' => ['Ethylenglykol-Konzentrat 20 l','160','fluid_supply:ethylene_glycol_water;fluid_concentrate ; pack:20l;quantity'],
		'PG20' => ['Propylenglykol 30 % 20 l','150','fluid_supply:propylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity'],
		'EGALT' => ['Ethylenglykol (Altbestand)','140','fluid_supply:ethylene_glycol_water']];
	$list = function(array $supplies, array $change = []) use ($real,$m): array {
		$rows = $real('09');
		foreach($supplies as $code => [$title,$price,$reference]) $rows[] = [$m,'Hydraulik – Wärmeträger',$code,$title,$price,'accessory','Glykolgebinde',in_array($code,['EG20','EGALT'],true) ? '1' : '',$reference,'','','',''];
		foreach($rows as &$row) if(isset($change[$row[2]])) $row[8] = $change[$row[2]];
		return $rows;
	};
	$import($list($supplies));
	$check($option('EG20')['technicalref'] === 'fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity' && $option('EGK')['technicalref'] === 'fluid_supply:ethylene_glycol_water; fluid_concentrate; pack:20l; quantity'
		&& Items_Service_OptionRules::supply($option('EG600')['technicalref']) === ['form' => 'ready','percent' => '30','basis' => null,'pack' => ['amount' => '600','unit' => 'l'],'quantity' => false],'Supply data not imported or normalized');
	// Contradictory or malformed supply data is rejected before anything is written, with row and field; a quantity choice is
	// never maintained for a package.
	$before = $db->fetchAll('SELECT * FROM itemopt WHERE clientid = 500 ORDER BY id');
	$invalid = ['EG20' => ['fluid_ready:30/mass; pack:20l','fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; fluid_concentrate','fluid_supply:ethylene_glycol_water; quantity','fluid_supply:ethylene_glycol_water; pack:20 Liter',
		'fluid_supply:ethylene_glycol_water; fluid_ready:30,5/mass','fluid_supply:ethylene_glycol_water; fluid_ready:130/mass','fluid_supply:ethylene_glycol_water; fluid_ready:30/weight','fluid_supply:ethylene_glycol_water; pack:0l'],
		'MAG' => ['pack:20l; quantity'],'P3' => ['hydraulic_pump; pack:20l; quantity']];
	foreach($invalid as $code => $values) foreach($values as $value) {
		$rows = $list($supplies,[$code => $value]); $line = array_search($code,array_column($rows,2),true) + 2;
		try { $import($rows); $check(false,'Invalid supply data imported: '.$code.' '.$value); }
		catch(Items_Service_ImportValidation $e) { $errors = $e->report()['errors']; $check(count($errors) === 1 && $errors[0]['field'] === 'technicalref' && $errors[0]['reason'] === 'option_reference' && (int)$errors[0]['physicalLine'] === $line && $errors[0]['identifier'] === $code,'Invalid supply data error: '.$code.' '.$value.' '.json_encode($errors)); }
	}
	$check($db->fetchAll('SELECT * FROM itemopt WHERE clientid = 500 ORDER BY id') === $before,'Rejected supply data changed options');
	$optionDb = (new Items_Model_DbTable_Itemopt())->setClientId(500);
	try { $optionDb->updateOptionData((int)$option('MAG')['id'],['technicalref' => 'pack:20l; quantity']); $check(false,'Editor saved a quantity choice for a package'); }
	catch(Items_Service_ImportValueError $e) { $check($e->field === 'technicalref','Editor package quantity error: '.$e->field); }
	$check($optionDb->updateOptionData((int)$option('EGV')['id'],['technicalref' => 'fluid_supply:ethylene_glycol_water ; fluid_ready:30/volume ;pack:1000l']) === ['technicalref' => 'fluid_supply:ethylene_glycol_water; fluid_ready:30/volume; pack:1000l'],'Editor did not normalize supply data');

	// Comparison with the design medium: type, concentration and basis separately; a match only with complete data.
	$candidate = array_column(array_map(fn($c) => [$c['machine']['sku'],$c],$public($medium('ethylene_glycol_water'))['candidates']),1,0)[$m];
	$eg30 = ['mixture' => 'ethylene_glycol_water','basis' => 'mass_fraction','percent' => '30'];
	$offer = function(array $design, string $value = '') use ($scope,$adminSite,$equipmentSettings,$candidate,$m): array {
		$scope(500,$adminSite);
		return (new Shops_Service_SelectionEquipment())->offer((new Shops_Model_DbTable_Item())->getItemBySku($m),Shops_Service_SelectionEquipment::base($candidate),true,$equipmentSettings(),[],[],$value,[],null,$design);
	};
	$codes = fn(array $offer): array => array_merge(...array_map(fn($g) => array_column($g['options'],null,'code'),$offer['groups']));
	$states = fn(array $o): array => array_map(fn($code) => $o[$code]['fluid']['match'] ? $o[$code]['fluid']['concentration'] : 'other type',['EG20','EG600','EGV','EGK','PG20','EGALT']);
	$same = $codes($offer($eg30)); $higher = $codes($offer(['percent' => '40.0'] + $eg30)); $volume = $codes($offer(['basis' => 'volume_fraction'] + $eg30));
	$propylene = $codes($offer(['mixture' => 'propylene_glycol_water'] + $eg30)); $water = $codes($offer(['mixture' => 'water','basis' => null,'percent' => null]));
	$check($states($same) === ['confirmed','unverified','unverified','concentrate','other type','unverified'] && $same['EG20']['recommended'] && !$same['EGALT']['recommended'],'30 % by mass ethylene glycol: '.json_encode($states($same)));
	$check($states($higher) === ['deviating','unverified','unverified','concentrate','other type','unverified'] && $higher['EG20']['fluid']['design_percent'] === '40' && !$higher['EG20']['recommended'],'40 % by mass ethylene glycol: '.json_encode($higher['EG20']['fluid']));
	$check($volume['EG20']['fluid']['concentration'] === 'unverified' && $volume['EGV']['fluid']['concentration'] === 'confirmed' && $propylene['PG20']['fluid']['concentration'] === 'confirmed' && !$propylene['EG20']['fluid']['match']
		&& !$water['EG20']['fluid']['match'] && !isset($water['EG20']['fluid']['concentration']) && !$water['EG20']['recommended'],'Basis, propylene glycol or water design: '.json_encode([$volume['EG20']['fluid'],$water['EG20']['fluid']]));
	$translators = [];
	foreach(['de_DE','en_US'] as $locale) { $translators[$locale] = new DEEC_Translate($locale); $translators[$locale]->loadModule('shops'); }
	$formatter = fn(string $locale): Shops_Service_InquirySummary => new Shops_Service_InquirySummary($locale,fn($key,$args = []) => $translators[$locale]->t($key,$args));
	$de = $formatter('de_DE'); $en = $formatter('en_US');
	$check($de->fluid($same['EG20']['fluid']) === 'Glykolart und Konzentration stimmen mit der Auslegung überein (30 Massen-%). Die benötigte Füllmenge klären wir mit Ihnen.'
		&& $de->fluid($same['EG600']['fluid']) === 'Die Glykolart stimmt überein. Wir prüfen die Konzentration.' && $de->fluid($same['EGALT']['fluid']) === 'Die Glykolart stimmt überein. Wir prüfen die Konzentration.'
		&& $de->fluid($higher['EG20']['fluid']) === 'Die Glykolart stimmt überein, die Konzentration weicht ab (Lieferung 30 Massen-%, Auslegung 40 Massen-%). Die Betriebsdaten bleiben unverändert.'
		&& $de->fluid($same['EGK']['fluid']) === 'Konzentrat: Es wird vor dem Befüllen mit Wasser gemischt. Wir prüfen die Konzentration.'
		&& $de->supply($same['EG600']['supply']) === 'Fertigmischung 30 % (Bezugsbasis nicht angegeben) · 600 l je Gebinde' && $de->supply($same['EGK']['supply']) === 'Konzentrat · 20 l je Gebinde'
		&& $en->fluid($same['EG600']['fluid']) === 'The glycol type matches. We check the concentration.' && $en->supply($same['EG20']['supply']) === 'ready mix 30 % by mass · 20 l per container','Delivery texts: '.json_encode([$de->fluid($same['EG20']['fluid']),$de->fluid($higher['EG20']['fluid']),$de->supply($same['EG600']['supply']),$de->supply($same['EGK']['supply']),$en->fluid($same['EG600']['fluid']),$en->supply($same['EG20']['supply'])],JSON_UNESCAPED_UNICODE));

	// Supply data and the design concentration are part of the offer digest only with maintained supply data: a changed
	// container or price between showing and sending is shown again for review; the visitor's other answers are not touched.
	$shown = $offer($eg30); $value = $shown['digest'].':o:'.$codes($shown)['EG20']['key'];
	$check($offer($eg30,$value)['valid'] && !$offer(['percent' => '40'] + $eg30,$value)['valid'],'Choice with supply data not bound to the design concentration');
	$db->update('itemopt',['technicalref' => 'fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:25l; quantity'],['id = ?' => $option('EG20')['id']]);
	$check(!$offer($eg30,$value)['valid'],'Changed container data kept a shown choice valid');
	$db->update('itemopt',['technicalref' => $supplies['EG20'][2],'price' => '139.9000'],['id = ?' => $option('EG20')['id']]);
	$check(!$offer($eg30,$value)['valid'],'Changed container price kept a shown choice valid');
	$db->update('itemopt',['price' => '135.8000'],['id = ?' => $option('EG20')['id']]);
	$check($offer($eg30,$value)['valid'],'Restored container data not valid again');

	// Sent and documented: the matching ready mixture with the standard package, the concentrate, and an ethylene glycol delivery
	// wished under a water design (a separate wish; the water design values stay as calculated).
	$record = fn(int $id): array => json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]),true)['_selection']['bergcold_public'];
	$entry = fn(int $id, string $code): array => array_values(array_filter($record($id)['equipment']['selected'],fn($e) => $e['code'] === $code))[0];
	$matching = $send('eg',$m,['MAG','EG20']); $mixing = $send('eg',$m,['EGK']); $wish = $send('water',$m,['EG20']); $older = $send('eg',$m,['EGALT']); $changing = $send('eg',$m,['EG20']);
	$check($entry($matching,'EG20')['supply'] === ['form' => 'ready','percent' => '30','basis' => 'mass_fraction','pack' => ['amount' => '20','unit' => 'l'],'quantity' => true] && $entry($matching,'EG20')['fluid']['concentration'] === 'confirmed'
		&& $entry($matching,'EG20')['quantity'] === '1.0000' && $entry($matching,'EG20')['price'] === '135.8000' && $record($matching)['equipment']['totals']['known'] === '19365.8000'
		&& !in_array('equipment_fluid_review',$record($matching)['equipment']['reviews'],true) && in_array('equipment_fluid_review',$record($mixing)['equipment']['reviews'],true),'Documented deliveries: '.json_encode($entry($matching,'EG20')));
	$waterCandidate = array_column(array_map(fn($c) => [$c['machine']['sku'],$c],$public($medium(null))['candidates']),1,0)[$m];
	$check($entry($wish,'EG20')['fluid'] === ['variant' => 'ethylene_glycol_water','design' => 'water','match' => false] && abs($record($wish)['evidence']['cooling_capacity_kW'] - $waterCandidate['cooling_capacity_kW']) < 1e-9 && !isset($record($wish)['original_inputs']['fluid_mixture'])
		&& !isset($entry($older,'EGALT')['supply']) && $entry($older,'EGALT')['fluid']['concentration'] === 'unverified','Wished delivery under water or older delivery: '.json_encode([$entry($wish,'EG20')['fluid'],$record($wish)['evidence']['cooling_capacity_kW'] ?? null]));
	$summary = fn(int $id, string $locale = 'de_DE', bool $internal = false): string => json_encode($formatter($locale)->build(json_decode($db->fetchOne('SELECT f.fields FROM shopinquiryform f JOIN shopinquirydata d ON d.formid = f.id WHERE d.id = ?',[$id]),true),
		json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]),true),$db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$id]),$internal)['sections'],JSON_UNESCAPED_UNICODE);
	$check(str_contains($summary($matching),'Ethylenglykol 30 % 20 l (EG20) – + 135,80 EUR · Zubehör, lose geliefert · Fertigmischung 30 Massen-% · 20 l je Gebinde · Glykolart und Konzentration stimmen mit der Auslegung überein (30 Massen-%).')
		&& str_contains($summary($mixing),'Konzentrat · 20 l je Gebinde · Konzentrat: Es wird vor dem Befüllen mit Wasser gemischt.') && str_contains($summary($wish),'enthält Wasser-Ethylenglykol, abweichend vom Auslegungsmedium Wasser (gesonderter Wunsch)')
		&& str_contains($summary($mixing,'en_US'),'concentrate · 20 l per container · Concentrate: it is mixed with water before filling.'),'Summary of deliveries: '.$summary($matching));

	// Taken over: the matching delivery at its documented price; the concentrate and the older delivery stay to be checked by
	// sales (internal notes, review warning); a delivery whose container data changed since the inquiry is open without price.
	$draft = $take($matching);
	$check($prices($draft) === [[$m,12600.0,0],['MAG',6630.0,1],['EG20',135.8,1]] && (float)$draft['positions']['EG20']['quantity'] === 1.0 && (float)$draft['quote']['subtotal'] === 19365.8 && !$issues($draft['id'])
		&& str_contains($draft['quote']['notes'],'Fertigmischung 30 Massen-% · 20 l je Gebinde'),'Matching delivery taken over: '.json_encode([$prices($draft),$draft['quote']['notes']],JSON_UNESCAPED_UNICODE));
	$concentrate = $take($mixing);
	$check($prices($concentrate) === [[$m,12600.0,0],['EGK',160.0,1]] && in_array('equipment_review',$concentrate['warnings'] ?? [],true) && str_contains($concentrate['quote']['notes'],'Wir prüfen die Konzentration.')
		&& !str_contains($concentrate['positions']['EGK']['description'],'prüfen'),'Concentrate taken over: '.json_encode([$prices($concentrate),$concentrate['warnings'] ?? null]));
	$db->update('itemopt',['technicalref' => 'fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity'],['id = ?' => $option('EGALT')['id']]);
	$db->update('itemopt',['technicalref' => 'fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:25l; quantity'],['id = ?' => $option('EG20')['id']]);
	$legacy = $take($older); $changed = $take($changing);
	$check($prices($legacy) === [[$m,12600.0,0],['EGALT',140.0,1]] && !str_contains($legacy['quote']['notes'],'Gebindedaten'),'Older delivery without documented supply data: '.json_encode($prices($legacy)));
	$check($prices($changed) === [[$m,12600.0,0],['EG20',0.0,1]] && str_contains($changed['quote']['notes'],'Abweichung: Liefer- oder Gebindedaten geändert') && str_contains($changed['quote']['notes'],'Angefragt: Ethylenglykol 30 % 20 l (EG20) – 135,80 EUR')
		&& in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',array_map(fn($issue) => explode(':',$issue)[0],$issues($changed['id'])),true),'Changed container data taken over: '.json_encode([$prices($changed),$changed['quote']['notes'],$issues($changed['id'])],JSON_UNESCAPED_UNICODE));

	// Back to list 09 without deliveries for the following checks.
	$import($real('09'));
	echo "PASS: glycol deliveries with supply data (ready mixture by mass, volume or without basis, concentrate, other type, older delivery), import and editor rejection with row and field, comparison of type, concentration and basis, separate wish under water, binding to container data and price, documentation, DE/EN texts and quote takeover with open changed deliveries\n";
})();
