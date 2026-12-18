<?php

// Four-step cooling form with a heat transfer medium (anonymous, shaped like an earlier production form: operating data with the
// medium last, preliminary questions with the model, equipment alone, contact) bound to its own synthetic publication: three
// machines with unique planning profiles for ethylene and propylene glycol, a hydraulic design profile with pump classes, the
// central fluid properties and maintained option data at reference prices. The administration proposal converts it into three
// steps; tests/ui/inquiry-conversion.py saves exactly this form through the administration and sends water, ethylene and
// propylene glycol inquiries through it up to the quote draft. Nothing here stores the converted definition.
(function() use ($db,$adminSite,$service,$enabled,$scope,$adapter,$check,$reject,$work,$loadForm,$mapping) {
	require_once __DIR__.'/fixtures/fluid-correction.php';
	require_once __DIR__.'/fixtures/hydraulic-design.php';
	require_once __DIR__.'/fixtures/bergcold-attributes.php';
	technicalContext(50,500);
	// Own shop category, so category selections of the publication tests keep their 45 machines.
	$db->insert('category',['clientid' => 500,'shopid' => $adminSite,'type' => 'shop','activated' => 1,'title' => 'Synthetic media machines']); $category = (int)$db->lastInsertId();

	// Two synthetic compressor curves of the 20 kW class with their own active revisions (kW over Te/Tc in °C, documented below).
	require_once __DIR__.'/fixtures/bergcold.php';
	$curves = [];
	foreach(['ZZZ-MEDIA-COMP' => ['fixture:media:compressor','21.5'],'ZZZ-MEDIA-COMP-S' => ['fixture:media:compressor-small','19.9']] as $sku => [$key,$c0]) {
		$db->insert('item',['clientid' => 500,'catid' => 0,'sku' => $sku,'manufacturersku' => $sku.'-OEM','title' => 'Synthetic compressor '.$sku]);
		$record = bergcoldPolynomial($key,$c0,'5'); $record->data->model = $sku.'-OEM'; $record->data->refrigerant = 'R454B';
		bergcoldAttributeArchive((int)$db->lastInsertId(),$record); $curves[$sku] = $record->data->quantities->cooling_capacity->coefficients_C0_to_C9;
	}
	// Four synthetic machines with own SKUs, so no profile of other tests applies: 1, 2 and 4 compressors of the curve above and a
	// smaller one that covers 20 kW with water only. Titles without the refrigerant, so the administration search for it also keeps
	// those 45 machines. The 2050 has a special price without a fixed percentage of its list price.
	$machines = ['ZZZ-MEDIA-2050' => ['Synthetic chiller 2050',1,'11950.0000','10987.0000','ZZZ-MEDIA-COMP-S'],'ZZZ-MEDIA-2100' => ['Synthetic chiller 2100',1,'12600.0000',null,'ZZZ-MEDIA-COMP'],
		'ZZZ-MEDIA-2200' => ['Synthetic chiller 2200',2,'8540.0000','7686.0000','ZZZ-MEDIA-COMP'],'ZZZ-MEDIA-2400' => ['Synthetic chiller 2400',4,'31500.0000',null,'ZZZ-MEDIA-COMP']];
	$ids = [];
	foreach($machines as $sku => [$title,$count,$price,$special]) {
		$db->insert('item',['clientid' => 500,'catid' => 0,'sku' => $sku,'manufacturersku' => $sku,'title' => $title,'shopid' => $adminSite,'shopcatid' => $category,'shopenabled' => 1,'price' => $price,'specialprice' => $special,'currency' => 'EUR']);
		$ids[$sku] = (int)$db->lastInsertId();
	}
	bergcoldImportAttributes(array_map(fn($m) => [$m[4],(string)$m[1],'1','R454B'],$machines));
	$skus = array_keys($machines);

	// Maintained option lists of the 2100 machine (-1 = on request), anonymous and reproducible after the lists 05 and 09: in 09 the
	// pumps and the glycol filling change their display group, P3 costs 1,790 instead of 1,800, the premium package keeps its code
	// but contains IP3 instead of P3 plus LTA and ETV at 15,270 instead of on request, the unchanged MAG package changes its group
	// title and the maintenance contract gets a price. An unpublished twin machine and a foreign tenant carry the same codes.
	$header = ['parentsku','set','sku','title','price','deliverymode','configgroup','recommended','technicalref','includes','excludes','requires'];
	$hydraulic = 'Hydraulik – Pumpen und Pakete';
	$list = function(string $version, string $machine) use ($hydraulic): array {
		$new = $version === '09'; $pumps = $new ? 'Pumpen' : $hydraulic; $packages = $new ? 'Pakete und Sets' : 'Pakete';
		$pump = fn(string $code, string $price) => [$machine,$pumps,$code,'Pumpe '.$code,$price,'factory','Pumpenausführung','','hydraulic_pump','','',''];
		$part = fn(string $code, string $title, string $price, string $group = '') => [$machine,$hydraulic,$code,$title,$price,'accessory',$group,'','','','',''];
		return array_merge([$pump('P2','1200'),$pump('P3',$new ? '1790' : '1800'),$pump('P5','2100')],$new ? [$pump('IP3','2350')] : [],
			[$part('AF1P','Schmutzfänger AF1P','250'),$part('KFA','Füllarmatur KFA','300','Füllarmatur'),$part('KFB','Füllarmatur KFB','350','Füllarmatur'),$part('KCF','Kappenventil KCF','120')],
			$new ? [$part('LTA','Leitungsanschluss LTA','160'),$part('ETV','Entlüftungsventil ETV','90')] : [], [
			[$machine,'Regelung','DR','Druckregelung','0','','Lüfterregelung','','','','',''],
			[$machine,'Regelung','FRS','Lüfterregelung FRS','1420','factory','Lüfterregelung','','','','',''],
			[$machine,'Regelung','FEC','EC-Verflüssigerlüfter','5210','factory','','','','','FRS',''],
			[$machine,$packages,'MAG','Standard-Komplettpaket MAG','6630','factory','','','','P3; AF1P; FRS; KFA; KCF','',''],
			[$machine,$packages,'PREM','Premium-Paket',$new ? '15270' : '-1','factory','','','',$new ? 'IP3; AF1P; LTA; KFA; KCF; ETV' : 'P3; AF1P; KFA; KCF','',''],
			[$machine,'Zubehör','RP','Externe Bedientafel','310','accessory','','','','','',''],
			[$machine,'Zubehör','WVT','Wartungsvertrag',$new ? '6390' : '-1','service','','','','','',''],
			[$machine,'Zubehör','PIPE','Hydraulische Verrohrung','-1','accessory','','','','','',''],
			[$machine,'Zubehör','EHE','Elektroheizung','500','accessory','','','','','','P2 | P3 | P5'],
			[$machine,$new ? 'Hydraulik – Wärmeträger' : 'Wärmeträger','PG30','Füllung Propylenglykol 30 %','420','accessory','','','fluid_supply:propylene_glycol_water','','','']]);
	};
	// The regular option import (as Items_OptionController::importAction), per tenant.
	$importList = function(array $rows, int $client = 500) use ($db,$header): array {
		$stream = fopen('php://temp','w+'); foreach(array_merge([$header],$rows) as $row) fputcsv($stream,$row,';','"',''); rewind($stream);
		try { return (new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId($client)->importCsv($stream,';'); } finally { fclose($stream); }
	};
	$db->insert('item',['clientid' => 500,'catid' => 0,'sku' => 'ZZZ-MEDIA-2100-TWIN','manufacturersku' => 'ZZZ-MEDIA-2100','title' => 'Synthetic chiller 2100 (unpublished twin)','price' => '12600.0000','currency' => 'EUR']);
	$db->insert('client',['id' => 520,'company' => 'Synthetic foreign option owner']);
	$db->insert('item',['clientid' => 520,'catid' => 0,'sku' => 'ZZZ-MEDIA-2100','manufacturersku' => 'ZZZ-MEDIA-2100','title' => 'Foreign synthetic chiller 2100','price' => '12600.0000','currency' => 'EUR']);
	$list05 = array_merge($list('05','ZZZ-MEDIA-2100'),$list('05','ZZZ-MEDIA-2100-TWIN')); $list09 = array_merge($list('09','ZZZ-MEDIA-2100'),$list('09','ZZZ-MEDIA-2100-TWIN'));
	$imported = $importList($list05); $foreign = $importList($list('05','ZZZ-MEDIA-2100'),520);
	$check($imported['created'] === count($list05) && $foreign['created'] === count($list05) / 2,'Option list 05 not imported: '.json_encode([$imported,$foreign]));

	// Unique profiles for exactly these machines: ethylene and propylene glycol (planning), design targets with pump classes;
	// the central fluid properties are those of selection-hydraulics-db.php.
	$propylene = fluidCorrectionFixture('fixture:media:pg',$skus); $propylene->data->mixture = 'propylene_glycol_water'; $propylene->data->title = 'Synthetic propylene glycol profile';
	foreach([['10','-3.0','0.980','1.000','1.03','1.10'],['20','-7.1','0.972','0.990','1.07','1.18'],['30','-12.9','0.960','0.985','1.12','1.30'],['40','-21.1','0.950','0.975','1.18','1.42'],['50','-33.5','0.940','0.970','1.25','1.55']] as $i => [$c,$f,$q,$p,$v,$dp])
		$propylene->data->rows[$i] = (object)['concentration_percent' => $c,'freezing_degC' => $f,'cooling_capacity' => $q,'power_input' => $p,'volume_flow' => $v,'pressure_loss' => $dp];
	$datasets = [fluidCorrectionFixture('fixture:media:eg',$skus),$propylene,hydraulicDesignFixture('fixture:media:hydraulic',$skus,['5','3','8'],1,'operator_specification',hydraulicPumps())];
	(new Items_Service_TechnicalDataset())->importJson(Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import','format_version' => 1,'datasets' => $datasets]));
	$factors = ['ethylene_glycol_water' => 0.970,'propylene_glycol_water' => 0.960];

	// The four-step source: medium last in the operating data, two preliminary questions, free text and model choice, equipment
	// alone, contact with paired columns. Settings carry the real field roles; option keys "0"/"1" and a label-keyed dependency.
	$number = fn(string $name, string $label, string $unit, array $attribs, array $extra = []) => ['name' => $name,'type' => 'number','label' => $label,'unit' => $unit,'required' => true,'attribs' => $attribs] + $extra;
	$advanced = fn(string $name, string $label, string $unit) => ['name' => $name,'type' => 'number','label' => $label,'unit' => $unit,'depends_on' => 'erweitert','depends_value' => '1','attribs' => ['min' => 0,'step' => 'any']];
	$source = [
		'1' => [
			['name' => 'einsatzbereich','type' => 'select','label' => 'Einsatzbereich','required' => true,'options' => ['' => 'Bitte wählen','0' => 'Prozesskühlung','1' => 'Klimakälte','2' => 'Maschinenkühlung']],
			$number('kuehlleistung','Benötigte Kühlleistung','kW',['min' => 1,'max' => 1000,'step' => 'any']),
			$number('vorlauf_temp','Vorlauftemperatur','°C',['min' => -10,'max' => 25,'step' => 'any']),
			$number('umgebung_temp_max','Maximale Umgebungstemperatur','°C',['min' => -20,'max' => 50,'step' => 'any']),
			['name' => 'erweitert','type' => 'checkbox','label' => 'Erweiterte Betriebsbedingungen'],
			$advanced('spreizung','Temperaturspreizung','K'),
			$advanced('differenzdruck','Externer Differenzdruck','bar'),
			['name' => 'medium','type' => 'select','label' => 'Wärmeträger','required' => true,'default' => '0','options' => (object)['0' => 'Wasser','1' => 'Wasser/Glykol'],'depends' => ['Wasser/Glykol' => [
				['name' => 'glykol_typ','type' => 'select','label' => 'Glykolart','required' => true,'options' => ['' => 'Bitte wählen','eg' => 'Ethylenglykol','pg' => 'Propylenglykol']],
				['name' => 'glykol_anteil','type' => 'number','label' => 'Glykolanteil, Massenanteil','unit' => '%','required' => true,'attribs' => ['min' => 10,'max' => 60,'step' => 'any']]]]],
		],
		'2' => [
			['name' => 'pumpe','type' => 'select','label' => 'Pumpe gewünscht','required' => true,'options' => ['' => 'Bitte wählen','0' => 'Nein','1' => 'Ja']],
			['name' => 'geraeuschreduktion','type' => 'select','label' => 'Geräuschreduktion','options' => (object)['0' => 'Nein','1' => 'Ja'],'default' => '0'],
			['name' => 'freitext_optionen','type' => 'textarea','label' => 'Besondere Hinweise','attribs' => ['rows' => 3,'maxlength' => 2000]],
			['name' => 'bergcold_choice','type' => 'hidden'],
		],
		'3' => [['name' => 'ausstattung','type' => 'hidden']],
		'4' => [
			['name' => 'firma','type' => 'text','label' => 'Firma','required' => true,'col' => 6],
			['name' => 'ansprechpartner','type' => 'text','label' => 'Ansprechpartner','required' => true,'col' => 6],
			['name' => 'email','type' => 'email','label' => 'E-Mail','required' => true,'col' => 6],
			['name' => 'telefon','type' => 'tel','label' => 'Telefon','col' => 6],
			['name' => 'plz','type' => 'text','label' => 'PLZ','required' => true,'col' => 4],
			['name' => 'stadt','type' => 'text','label' => 'Stadt','required' => true,'col' => 8],
			['name' => 'projektname','type' => 'text','label' => 'Projekt'],
			['name' => 'privacy','type' => 'checkbox','label' => 'Ich habe die <a href="/datenschutz" target="_blank">Datenschutzerklärung</a> gelesen.','required' => true],
		],
		'_settings' => ['selection' => ['method' => Items_Service_SelectionMethods::COOLING,'automatic_quote' => false,'step' => '1','item_field' => 'bergcold_choice','water_field' => 'vorlauf_temp','ambient_field' => 'umgebung_temp_max','capacity_field' => 'kuehlleistung',
			'equipment' => ['step' => '3','field' => 'ausstattung',
				'hints' => [['field' => 'einsatzbereich','values' => ['0'],'groups' => ['Regelung']],['field' => 'pumpe','values' => ['1'],'groups' => [$hydraulic],'components' => ['Pumpenausführung'],'require' => true],['field' => 'geraeuschreduktion','values' => ['1'],'groups' => ['Zubehör']]],
				'rules' => [['type' => 'one_of','options' => [['group' => $hydraulic,'code' => 'P2'],['group' => $hydraulic,'code' => 'P3'],['group' => $hydraulic,'code' => 'P5']]]]],
			'fluid' => ['medium_field' => 'medium','water' => ['0'],'glycol' => ['1'],'type_field' => 'glykol_typ','types' => ['eg' => 'ethylene_glycol_water','pg' => 'propylene_glycol_water'],'concentration_field' => 'glykol_anteil','concentration_basis' => 'mass_fraction'],
			'hydraulics' => ['spread_field' => 'spreizung','pressure_field' => 'differenzdruck']]],
	];
	Shops_Model_FormConfig::normalize(json_decode(json_encode($source),true));
	$db->insert('shopinquiryform',['clientid' => 500,'shopid' => $adminSite,'quotetemplateid' => 0,'title' => 'Kaltwassersatz anfragen','description' => 'Synthetische Ausgangsfassung mit vier Schritten.','language' => 'de','fields' => json_encode($source,JSON_UNESCAPED_UNICODE)]);
	$form = (int)$db->lastInsertId();
	$service->save($adminSite,array_replace($enabled,['formid' => $form,'items' => array_values($ids)]),'');
	$bound = $mapping($form);
	$check($bound['storage'] === 'database' && $bound['fluid']['types']['pg'] === 'propylene_glycol_water' && $bound['equipment']['step'] === '3' && $service->options($adminSite,$form)['status'] === 'enabled','Four-step source form not bound with its fluid and equipment settings');
	$stored = $loadForm($form)['fields'];
	$source['_settings'] = json_decode($stored,true)['_settings'];

	// Operating point 20 kW, 10 °C supply, 35 °C ambient, standard spread 5 K. Expected values from the test data alone:
	// water reference of the synthetic compressor, the profile factor at 30 %, fluid properties at the table nodes 10/15 °C.
	$properties = []; foreach(fluidPropertiesBundle()->datasets as $dataset) $properties[$dataset->data->mixture] = $dataset->data;
	$flow = function(string $mixture, float $kW) use ($properties): float {
		$data = $properties[$mixture]; $row = array_search($mixture === 'water' ? '0' : '0.3',$data->concentrations,true);
		$at = fn(string $t) => $data->properties[$row][array_search($t,$data->temperatures_degC,true)];
		$cp = ((float)$at('10')->specific_heat_J_kg_K + (float)$at('15')->specific_heat_J_kg_K) / 2;
		return 3600 * 1000 * $kW / ($cp * 5) / (float)$at('10')->density_kg_m3;
	};
	$point = ['water_outlet_degC' => '10','ambient_degC' => '35','required_cooling_kW' => '20'];
	$medium = fn(?string $mixture) => $mixture === null ? $point : $point + ['fluid_mixture' => $mixture,'fluid_concentration_basis' => 'mass_fraction','fluid_concentration_percent' => '30'];
	$ip = 0; $public = function(array $input) use ($scope,$adminSite,$adapter,$bound,&$ip) { $scope(500,$adminSite); $_SERVER['REMOTE_ADDR'] = '203.0.113.'.(++$ip % 200 + 20); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []); return $adapter->compare($bound,$input); };
	// Water reference from the documented coefficients alone: the fixed approaches give Te = 10 - 5 = 5 °C and Tc = 35 + 15 = 50 °C;
	// the machine capacity is the number of compressors times the cubic Te/Tc polynomial C0..C9 (22.0 kW and 20.4 kW per compressor).
	$polynomial = fn(array $c, float $te, float $tc) => array_sum(array_map(fn($coefficient, $term) => (float)$coefficient * $term,$c,[1,$te,$tc,$te ** 2,$te * $tc,$tc ** 2,$te ** 3,$te ** 2 * $tc,$te * $tc ** 2,$tc ** 3]));
	$reference = array_map(fn($m) => $m[1] * $polynomial($curves[$m[4]],10 - 5,35 + 15),$machines);
	$check(abs($reference['ZZZ-MEDIA-2100'] - 22.0) < 1e-12 && abs($reference['ZZZ-MEDIA-2050'] - 20.4) < 1e-12,'Independent water reference of the synthetic curves: '.json_encode($reference));
	$water = $public($medium(null));
	$check(array_column(array_column($water['candidates'],'machine'),'sku') === ['ZZZ-MEDIA-2050','ZZZ-MEDIA-2100','ZZZ-MEDIA-2200'],'Water recommendations (adequate top three): '.json_encode(array_column(array_column($water['candidates'],'machine'),'sku')));
	foreach($water['candidates'] as $candidate) $check(abs($candidate['cooling_capacity_kW'] - $reference[$candidate['machine']['sku']]) < 1e-9,'Water capacity of '.$candidate['machine']['sku'].' differs from the independent value: '.$candidate['cooling_capacity_kW']);
	$expected = [];
	foreach(['water' => null,'ethylene_glycol_water' => 'ethylene_glycol_water','propylene_glycol_water' => 'propylene_glycol_water'] as $case => $mixture) {
		$result = $public($medium($mixture));
		$bySku = array_column(array_map(fn($c) => [$c['machine']['sku'],$c],$result['candidates']),1,0);
		$first = $bySku['ZZZ-MEDIA-2100'];
		$capacity = $reference['ZZZ-MEDIA-2100'] * ($factors[$mixture] ?? 1.0);
		// With glycol the 2050 falls below the demand (20.4 kW x 0.97 or 0.96) and is no longer recommended; water values never stand in.
		$check(array_keys($bySku) === ($mixture === null ? ['ZZZ-MEDIA-2050','ZZZ-MEDIA-2100','ZZZ-MEDIA-2200'] : ['ZZZ-MEDIA-2100','ZZZ-MEDIA-2200','ZZZ-MEDIA-2400']) && ($mixture === null || $reference['ZZZ-MEDIA-2050'] * $factors[$mixture] < 20),'Recommendations for '.$case.': '.json_encode(array_keys($bySku)));
		$check(abs($first['cooling_capacity_kW'] - $capacity) < 1e-9 && abs($first['deviation_kW'] - ($capacity - 20)) < 1e-9,'Corrected capacity or reserve for '.$case.': '.json_encode($first));
		$check($mixture === null ? !isset($first['fluid']) : ($first['fluid']['mixture'] === $mixture && (float)$first['fluid']['concentration_percent'] === 30.0 && abs($first['fluid']['reference_cooling_capacity_kW'] - $reference['ZZZ-MEDIA-2100']) < 1e-9),'Medium of '.$case.' not applied (or fallback to water): '.json_encode($first['fluid'] ?? null));
		$h = $first['hydraulics'];
		$check($h['status'] === 'calculated' && $h['temperature_spread_K']['value'] === 5.0 && abs($h['required']['volume_flow_m3_h'] - $flow($mixture ?? 'water',20)) < 1e-6 && abs($h['machine']['volume_flow_m3_h'] - $flow($mixture ?? 'water',$capacity)) < 1e-6,'Flows at demand and at machine capacity for '.$case.': '.json_encode($h));
		$expected[$case] = ['capacity' => $capacity,'reserve' => $capacity - 20,'required_flow' => $flow($mixture ?? 'water',20),'machine_flow' => $flow($mixture ?? 'water',$capacity),'factor' => $factors[$mixture] ?? null];
	}
	// Water values must not appear for glycol: the corrected capacities differ from the water reference.
	$check($expected['ethylene_glycol_water']['capacity'] < $expected['water']['capacity'] && $expected['propylene_glycol_water']['capacity'] < $expected['ethylene_glycol_water']['capacity'] && $expected['propylene_glycol_water']['required_flow'] > $expected['water']['required_flow'],'Glycol cases not distinguishable from water');
	// Without a profile for another concentration basis or an unknown share no machine is recommended (no silent water values).
	$check($public(array_replace($medium('propylene_glycol_water'),['fluid_concentration_basis' => 'volume_fraction']))['candidates'] === [] && $public(array_replace($medium('ethylene_glycol_water'),['fluid_concentration_percent' => '5']))['candidates'] === [],'Glycol outside the profiles recommended');
	// The pump classes come from the design profile with the propylene glycol flow; 2 bar external pressure suggests P3.
	$pumps = $public($medium('propylene_glycol_water') + ['external_pressure_bar' => '2'])['candidates'][0]['hydraulics']['pumps'];
	$check($pumps['suggested_class'] === 'P3' && $pumps['required_external_bar'] === 2.0,'Pump design for propylene glycol: '.json_encode($pumps));
	$check($loadForm($form)['fields'] === $stored,'Selection checks changed the source form');
	technicalContext(50,500);

	// Older inquiries after a catalogue change. Inquiries chosen with list 05 keep their stored choice and integrity proof when list
	// 09 is imported; the open form returns to review; the quote takeover continues an unchanged option after a pure group change,
	// shows a changed package, unit or technical meaning as the documented wish next to today's version (open until decided),
	// never maps to another machine, tenant or an ambiguous code and keeps a wish whose options were all removed.
	Zend_Controller_Action_HelperBroker::addPath(dirname(__DIR__,2).'/application/controllers/helpers','Application_Controller_Action_Helper');
	Zend_Registry::set('Zend_Locale',new Zend_Locale('de_DE')); Zend_Registry::set('Zend_Currency',new Zend_Currency('EUR','de_DE'));
	$translator = new DEEC_Translate('de_DE'); foreach(['contacts','sales'] as $module) $translator->loadModule($module); Zend_Registry::set('DEEC_Translate',$translator);
	$db->insert('contact',['contactid' => 9730,'catid' => 0,'clientid' => 500,'name1' => 'Synthetic catalogue change customer']); $customer = (int)$db->lastInsertId();
	$mixtures = ['water' => null,'eg' => 'ethylene_glycol_water','pg' => 'propylene_glycol_water'];
	$answers = ['water' => ['medium' => '0'],'eg' => ['medium' => '1','glykol_typ' => 'eg','glykol_anteil' => '30'],'pg' => ['medium' => '1','glykol_typ' => 'pg','glykol_anteil' => '30']];
	$equipmentSettings = fn() => Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize(json_decode($loadForm($form)['fields'],true)),$mapping($form))['equipment'];
	$offerOf = function(array $candidate, string $kind, string $value = '') use ($scope,$adminSite,$equipmentSettings,$mixtures,$medium) {
		$scope(500,$adminSite); $item = (new Shops_Model_DbTable_Item())->getItemBySku($candidate['machine']['sku']);
		return (new Shops_Service_SelectionEquipment())->offer($item,Shops_Service_SelectionEquipment::base($candidate),array_key_exists('base_price',$candidate),$equipmentSettings(),[],[],$value,[],null,Shops_Service_SelectionEquipment::medium($medium($mixtures[$kind])));
	};
	$sent = 0;
	// Sends one inquiry like the shop: the visitor's choice from the offer shown, verified again when stored ($between runs in between).
	$send = function(string $kind, string $sku, array $codes, ?callable $between = null) use ($db,$scope,$adminSite,$adapter,$loadForm,$form,$public,$medium,$mixtures,$answers,$offerOf,$customer,&$sent): int {
		$candidate = array_column(array_map(fn($c) => [$c['machine']['sku'],$c],$public($medium($mixtures[$kind]))['candidates']),1,0)[$sku];
		$offer = $offerOf($candidate,$kind); $byCode = array_merge(...array_map(fn($g) => array_column($g['options'],null,'code'),$offer['groups'] ?: [['options' => []]]));
		// "EG20*3": three containers of EG20.
		$value = $offer['digest'].':'.implode(',',array_map(function($code) use ($byCode) { [$code,$count] = explode('*',$code.'*1'); return 'o:'.$byCode[$code]['key'].($count > 1 ? 'x'.$count : ''); },$codes));
		if($between) $between();
		$posted = ['einsatzbereich' => '0','kuehlleistung' => '20','vorlauf_temp' => '10','umgebung_temp_max' => '35','pumpe' => '0','geraeuschreduktion' => '0','bergcold_choice' => $candidate['choice'],'ausstattung' => $value,
			'firma' => 'Synthetic Cooling GmbH','ansprechpartner' => 'Synthetic Person','email' => 'catalogue-change-'.(++$sent).'@example.test','plz' => '12345','stadt' => 'Teststadt','privacy' => '1'] + $answers[$kind];
		$verify = function(array $selected) use ($offerOf,$kind,$value) {
			$current = $offerOf($selected,$kind,$value);
			if(!$current['valid']) throw new DomainException('Selection equipment changed',Shops_Service_SelectionEquipment::CHANGED);
			return Shops_Service_SelectionEquipment::evidence($current);
		};
		$scope(500,$adminSite); $_SERVER['REMOTE_ADDR'] = '198.51.100.'.($sent % 200 + 20); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []);
		$saved = $adapter->submit($loadForm($form),$posted,$posted,bin2hex(random_bytes(16)),$verify);
		technicalContext(50,500); $db->update('shopinquirydata',['contactid' => $customer],['id = ?' => $saved['id']]);
		return (int)$saved['id'];
	};
	$take = function(int $id) use ($db): array {
		technicalContext(50,500); $created = (new Contacts_Service_InquiryWorkflow())->createQuoteDraft($id);
		$rows = $db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? AND deleted = 0 ORDER BY id',[$created['id']]);
		return $created + ['quote' => $db->fetchRow('SELECT * FROM quote WHERE id = ?',[$created['id']]),'rows' => $rows,'positions' => array_column($rows,null,'sku')];
	};
	$prices = fn(array $draft) => array_map(fn($row) => [$row['sku'],(float)$row['price'],(int)!empty($row['masterid'])],$draft['rows']);
	// Requested titles and prices, today's version and deviations are internal: never in a position text (printed, also without prices).
	$internal = fn(array $draft): bool => !preg_match('/Angefragt|Heute:|Abweichung|geändert|hieß bei der Anfrage|nicht mehr verfügbar|nicht eindeutig|\d,\d\d EUR/u',implode("\n",array_column($draft['rows'],'description')));
	$issues = function(int $quoteId) use ($db,$translator): array {
		technicalContext(50,500); Zend_Registry::set('DEEC_Translate',$translator);
		return array_map(fn($e) => $e['message'].(count($e['args']) > 1 ? ': '.$translator->t((string)$e['args'][1]) : ''),(new DEEC_Document_FinalizeValidator())->validate($db->fetchRow('SELECT * FROM quote WHERE id = ?',[$quoteId]),'sales','quote')['errors']);
	};
	$recalculate = fn(int $quoteId) => Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($quoteId,'sales','quote');
	$option = fn(string $code, int $client = 500, string $machine = 'ZZZ-MEDIA-2100') => $db->fetchRow('SELECT o.* FROM itemopt o JOIN item i ON i.id = o.parentid WHERE i.sku = ? AND i.clientid = ? AND o.clientid = ? AND o.sku = ? AND o.deleted = 0',[$machine,$client,$client,$code]);

	// List 05: P3 with propylene glycol, the premium package with accessories and open prices (ethylene glycol), MAG and RP with
	// water, the glycol filling, P3 again for the ambiguity, other machine and tenant cases.
	$old = ['pg' => $send('pg','ZZZ-MEDIA-2100',['P3']),'eg' => $send('eg','ZZZ-MEDIA-2100',['PREM','RP','WVT','PIPE']),'water' => $send('water','ZZZ-MEDIA-2100',['MAG','RP']),
		'fill' => $send('pg','ZZZ-MEDIA-2100',['PG30']),'ambiguous' => $send('pg','ZZZ-MEDIA-2100',['P3']),'removed' => $send('pg','ZZZ-MEDIA-2100',['P3'])];
	$inquiryData = $db->fetchPairs('SELECT id, data FROM shopinquirydata WHERE id IN ('.implode(',',$old).')');
	$record = fn(int $id) => json_decode($inquiryData[$id],true)['_selection']['bergcold_public']['equipment'];
	$check($record($old['eg'])['totals'] === ['known' => '12910.0000','complete' => false,'currency' => 'EUR'] && array_column($record($old['eg'])['selected'],'code') === ['P3','AF1P','KFA','KCF','PREM','RP','WVT','PIPE'] && $record($old['pg'])['totals']['known'] === '14400.0000','List 05 inquiries not documented as shown: '.json_encode($record($old['eg'])['selected']));
	$quoted = $db->fetchAll('SELECT * FROM quotepos ORDER BY id');

	// The open form chose with list 05; list 09 is imported before sending: the inquiry returns to review and nothing is stored.
	$count = (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	try { $send('pg','ZZZ-MEDIA-2100',['P3'],function() use ($importList,$list09,&$imported) { $imported = $importList($list09); }); $check(false,'Changed offer stored from an open form'); }
	catch(DomainException $e) { $check($e->getCode() === Shops_Service_SelectionEquipment::CHANGED && (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata') === $count,'Open form with a changed offer not sent back to review: '.$e->getMessage()); }
	$check($imported['created'] === 6 && $imported['removed'] === 0,'List 09 import: '.json_encode($imported));
	$p3 = $option('P3'); $again = $importList($list09);
	$stable = fn(array $row) => array_diff_key($row,['modified' => 0,'modifiedby' => 0]);
	$check($again['created'] === 0 && $again['removed'] === 0 && $stable($option('P3')) === $stable($p3),'Identical repeat import changed options: '.json_encode($again));
	foreach($old as $id) {
		$row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$id]);
		$check($row['data'] === $inquiryData[$id] && Shops_Service_InquirySummary::evidence(json_decode($row['data'],true),$row)['sha256'] !== '','Older inquiry changed or lost its integrity proof: '.$id);
	}

	// P3 only changed its group: continued at the documented 1,800 with today's 1,790 named; nothing open.
	$pg = $take($old['pg']);
	$check($prices($pg) === [['ZZZ-MEDIA-2100',12600.0,0],['P3',1800.0,1]] && (float)$pg['quote']['subtotal'] === 14400.0 && !$issues($pg['id']) && (int)$pg['positions']['P3']['itemid'] === $ids['ZZZ-MEDIA-2100'],'P3 after a pure group change: '.json_encode([$prices($pg),$issues($pg['id']),$pg['quote']['notes']],JSON_UNESCAPED_UNICODE));
	$check(str_contains($pg['quote']['notes'],'Angefragt: 1.800,00 EUR, aktuell: 1.790,00 EUR') && !str_contains($pg['quote']['notes'],'nicht mehr verfügbar'),'P3 price change not named: '.$pg['quote']['notes']);
	// The glycol filling changed its group as well and keeps its matching medium.
	$fill = $take($old['fill']);
	$check($prices($fill) === [['ZZZ-MEDIA-2100',12600.0,0],['PG30',420.0,1]] && !$issues($fill['id']),'Glycol filling after a group change: '.json_encode([$prices($fill),$issues($fill['id'])]));
	// PREM kept its code but not its content: documented wish and today's version side by side in the internal notes, open until
	// decided, the position text names only the requested contents; WVT was on request and shows today's 6,390 only as a proposal;
	// the known subtotal stays 12,910 with three open prices.
	$eg = $take($old['eg']); $prem = $eg['quote']['notes'];
	$check($prices($eg) === [['ZZZ-MEDIA-2100',12600.0,0],['PREM',0.0,1],['RP',310.0,1],['WVT',0.0,1],['PIPE',0.0,1]] && (float)$eg['quote']['subtotal'] === 12910.0,'Older premium inquiry after list 09: '.json_encode($prices($eg)));
	foreach(['Angefragt: Premium-Paket (PREM) – Preis auf Anfrage','Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF','Heute: Premium-Paket (PREM) – 15.270,00 EUR','Enthält: Pumpe IP3, Schmutzfänger AF1P, Leitungsanschluss LTA, Füllarmatur KFA, Kappenventil KCF, Entlüftungsventil ETV','Inhalt geändert'] as $part)
		$check(str_contains($prem,$part),'Premium package does not separate documented and current version ('.$part.'): '.$prem);
	$check($eg['positions']['PREM']['description'] === 'Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF' && $internal($eg),'Premium position text names more than the requested contents: '.$eg['positions']['PREM']['description']);
	$check(str_contains($eg['quote']['notes'],'Wartungsvertrag') && str_contains($eg['quote']['notes'],'6.390,00 EUR') && str_contains($eg['quote']['notes'],'Premium-Paket'),'Proposal or deviation not noted: '.$eg['quote']['notes']);
	$check(count(array_filter($issues($eg['id']),fn($issue) => str_starts_with($issue,'DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED'))) === 3,'Open premium package or prices finalizable: '.json_encode($issues($eg['id'])));
	// The unchanged MAG package only changed its group title.
	$water = $take($old['water']);
	$check($prices($water) === [['ZZZ-MEDIA-2100',12600.0,0],['MAG',6630.0,1],['RP',310.0,1]] && (float)$water['quote']['subtotal'] === 19540.0 && !$issues($water['id']) && str_contains($water['positions']['MAG']['description'],'Enthält: Pumpe P3'),'Unchanged package after a group title change: '.json_encode([$prices($water),$issues($water['id'])]));
	// Staff decisions stay: today's premium version taken over at its price and the open prices entered; a repeated takeover and
	// a reload change nothing.
	foreach(['PREM' => '15270.0000','WVT' => '6390.0000','PIPE' => '900.0000'] as $code => $price) $db->update('quotepos',['price' => $price],['id = ?' => $eg['positions'][$code]['id']]);
	$recalculate($eg['id']); $decided = $db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? ORDER BY id',[$eg['id']]);
	$check(!$issues($eg['id']) && (float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?',[$eg['id']]) === 35470.0,'Decided premium quote still blocked or wrong: '.json_encode($issues($eg['id'])));
	$check((new Contacts_Service_InquiryWorkflow())->createQuoteDraft($old['eg']) === ['id' => $eg['id'],'created' => false] && $db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? ORDER BY id',[$eg['id']]) === $decided,'Repeated takeover changed the decided quote');

	// An ambiguous code (P3 maintained twice), another machine or tenant with P3 while it is gone here: no foreign mapping.
	$set = (int)$db->fetchOne("SELECT s.id FROM itemoptset s JOIN item i ON i.id = s.parentid WHERE i.sku = 'ZZZ-MEDIA-2100' AND i.clientid = 500 AND s.clientid = 500 AND s.title = 'Zubehör' AND s.deleted = 0");
	$db->insert('itemopt',['clientid' => 500,'parentid' => $ids['ZZZ-MEDIA-2100'],'itemid' => $ids['ZZZ-MEDIA-2100'],'optsetid' => $set,'sku' => 'P3','title' => 'Pumpe P3 (Ersatzteil)','price' => '640.0000','ordering' => 99]); $duplicate = (int)$db->lastInsertId();
	$ambiguous = $take($old['ambiguous']);
	$check($prices($ambiguous) === [['ZZZ-MEDIA-2100',12600.0,0],['P3',0.0,1]] && str_contains($ambiguous['quote']['notes'],'Heute: nicht eindeutig zuzuordnen') && $internal($ambiguous) && in_array('DOCUMENT_VALIDATION_POSITION_CONFIGURATION: '.$translator->t('POSITIONS_CONFIGURATION_AMBIGUOUS',['P3']),$issues($ambiguous['id']),true),'Ambiguous code mapped: '.json_encode([$prices($ambiguous),$issues($ambiguous['id'])]));
	$db->delete('itemopt',['id = ?' => $duplicate]);
	$db->update('itemopt',['deleted' => 1],['id = ?' => $option('P3')['id']]);
	$removed = $take($old['removed']);
	$check($option('P3',500,'ZZZ-MEDIA-2100-TWIN') && $option('P3',520) && $prices($removed) === [['ZZZ-MEDIA-2100',12600.0,0],['P3',0.0,1]] && (int)$removed['positions']['P3']['itemid'] === $ids['ZZZ-MEDIA-2100'] && str_contains($removed['quote']['notes'],'Heute: nicht mehr verfügbar') && $internal($removed)
		&& in_array('DOCUMENT_VALIDATION_POSITION_CONFIGURATION: '.$translator->t('POSITIONS_CONFIGURATION_UNKNOWN',['P3']),$issues($removed['id']),true),'Removed option mapped to the twin or a foreign tenant: '.json_encode([$prices($removed),$issues($removed['id'])]));
	$db->update('itemopt',['deleted' => 0],['id = ?' => $p3['id']]);
	technicalContext(50,520); $reject(fn() => (new Contacts_Service_InquiryWorkflow())->createQuoteDraft($old['water']),'Foreign tenant took over an inquiry'); technicalContext(50,500);

	// List 09 inquiries: P3 with propylene glycol 14,390; the premium package with ethylene glycol 27,870 (IP3, AF1P, LTA, KFA, KCF
	// and ETV each once); premium, RP, WVT and PIPE 34,570 known with only PIPE open; the special prices taken over exactly.
	$new = ['pg' => $send('pg','ZZZ-MEDIA-2100',['P3']),'eg' => $send('eg','ZZZ-MEDIA-2100',['PREM']),'all' => $send('eg','ZZZ-MEDIA-2100',['PREM','RP','WVT','PIPE']),
		'unit' => $send('pg','ZZZ-MEDIA-2100',['P3']),'technical' => $send('pg','ZZZ-MEDIA-2100',['P3']),'unavailable' => $send('water','ZZZ-MEDIA-2100',['RP']),'dropped' => $send('water','ZZZ-MEDIA-2100',['RP','WVT']),
		'special' => $send('water','ZZZ-MEDIA-2200',[]),'other' => $send('water','ZZZ-MEDIA-2050',[])];
	$draft = $take($new['pg']);
	$check($prices($draft) === [['ZZZ-MEDIA-2100',12600.0,0],['P3',1790.0,1]] && (float)$draft['quote']['subtotal'] === 14390.0 && !$issues($draft['id']),'List 09 propylene glycol with P3: '.json_encode($prices($draft)));
	$draft = $take($new['eg']); $contents = $draft['positions']['PREM']['description'];
	$check($prices($draft) === [['ZZZ-MEDIA-2100',12600.0,0],['PREM',15270.0,1]] && (float)$draft['quote']['subtotal'] === 27870.0 && !$issues($draft['id']) && !str_contains($contents,'Angefragt'),'List 09 ethylene glycol with the premium package: '.json_encode($prices($draft)));
	foreach(['Pumpe IP3','Schmutzfänger AF1P','Leitungsanschluss LTA','Füllarmatur KFA','Kappenventil KCF','Entlüftungsventil ETV'] as $part) $check(substr_count($contents,$part) === 1,'Premium content not named exactly once: '.$part.' / '.$contents);
	$all = $take($new['all']);
	$check($prices($all) === [['ZZZ-MEDIA-2100',12600.0,0],['PREM',15270.0,1],['RP',310.0,1],['WVT',6390.0,1],['PIPE',0.0,1]] && (float)$all['quote']['subtotal'] === 34570.0 && $issues($all['id']) === ['DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED'],'List 09 premium with accessories: '.json_encode([$prices($all),$issues($all['id'])]));
	$special = $take($new['special']); $other = $take($new['other']);
	$check($prices($special) === [['ZZZ-MEDIA-2200',7686.0,0]] && $prices($other) === [['ZZZ-MEDIA-2050',10987.0,0]],'Special prices not taken over exactly: '.json_encode([$prices($special),$prices($other)]));
	// Same code with another unit or technical meaning, or no longer available: never taken over silently.
	$db->update('itemopt',['uom' => 'Satz'],['id = ?' => $p3['id']]); $unit = $take($new['unit']); $db->update('itemopt',['uom' => $p3['uom']],['id = ?' => $p3['id']]);
	$check($prices($unit) === [['ZZZ-MEDIA-2100',12600.0,0],['P3',0.0,1]] && str_contains($unit['quote']['notes'],'Abweichung: Einheit geändert') && $internal($unit) && in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',$issues($unit['id']),true),'Changed unit taken over: '.json_encode($prices($unit)));
	$db->update('itemopt',['technicalref' => 'hydraulic_pump:P5'],['id = ?' => $p3['id']]); $technical = $take($new['technical']); $db->update('itemopt',['technicalref' => $p3['technicalref']],['id = ?' => $p3['id']]);
	$check($prices($technical) === [['ZZZ-MEDIA-2100',12600.0,0],['P3',0.0,1]] && str_contains($technical['quote']['notes'],'Abweichung: technische Zuordnung geändert') && $internal($technical) && in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',$issues($technical['id']),true),'Same code with another technical meaning taken over: '.json_encode($prices($technical)));
	$rp = $option('RP'); $db->update('itemopt',['price' => '-2.0000'],['id = ?' => $rp['id']]); $unavailable = $take($new['unavailable']); $db->update('itemopt',['price' => $rp['price']],['id = ?' => $rp['id']]);
	$check($prices($unavailable) === [['ZZZ-MEDIA-2100',12600.0,0],['RP',0.0,1]] && str_contains($unavailable['quote']['notes'],'Angefragt: Externe Bedientafel (RP) – 310,00 EUR') && str_contains($unavailable['quote']['notes'],'Heute: nicht mehr verfügbar') && $internal($unavailable) && $issues($unavailable['id']),'Unavailable option taken over: '.json_encode($prices($unavailable)));
	// All options of the article removed: the stored wishes stay open; a free text and a free article position do not block; after
	// the clarification (today's price entered or the wish removed) the quote can be finalized.
	$db->update('itemopt',['deleted' => 1],['parentid = ?' => $ids['ZZZ-MEDIA-2100'],'clientid = ?' => 500]);
	$dropped = $take($new['dropped']); $master = (int)$dropped['positions']['ZZZ-MEDIA-2100']['id'];
	$positionDb = (new Sales_Model_DbTable_Quotepos())->setClientId(500);
	$positionDb->addPosition(['parentid' => $dropped['id'],'masterid' => $master,'possetid' => 0,'itemid' => 0,'sku' => '','title' => 'Hinweis','description' => 'Freitext zur Lieferung','price' => '','taxrate' => '','quantity' => '','currency' => 'EUR']);
	$positionDb->addPosition(['parentid' => $dropped['id'],'masterid' => $master,'possetid' => 0,'itemid' => $ids['ZZZ-MEDIA-2200'],'sku' => 'ZZZ-MEDIA-2200','title' => 'Leihgerät','description' => '','price' => 0,'taxrate' => (float)$dropped['positions']['ZZZ-MEDIA-2100']['taxrate'],'quantity' => 1,'total' => 0,'currency' => 'EUR']);
	$lost = array_values(array_filter($issues($dropped['id']),fn($issue) => str_starts_with($issue,'DOCUMENT_VALIDATION_POSITION_CONFIGURATION')));
	$check($prices($dropped) === [['ZZZ-MEDIA-2100',12600.0,0],['RP',0.0,1],['WVT',0.0,1]] && str_contains($dropped['quote']['notes'],'Angefragt: Externe Bedientafel (RP) – 310,00 EUR') && $internal($dropped) && $lost === ['DOCUMENT_VALIDATION_POSITION_CONFIGURATION: '.$translator->t('POSITIONS_CONFIGURATION_UNKNOWN',['RP']),'DOCUMENT_VALIDATION_POSITION_CONFIGURATION: '.$translator->t('POSITIONS_CONFIGURATION_UNKNOWN',['WVT'])],'Wishes of an article without options lost at finalization: '.json_encode([$prices($dropped),$issues($dropped['id'])]));
	$db->update('quotepos',['price' => '310.0000'],['id = ?' => $dropped['positions']['RP']['id']]); $db->update('quotepos',['deleted' => 1],['id = ?' => $dropped['positions']['WVT']['id']]); $recalculate($dropped['id']);
	$check(!array_filter($issues($dropped['id']),fn($issue) => str_starts_with($issue,'DOCUMENT_VALIDATION_POSITION_CONFIGURATION') || str_starts_with($issue,'DOCUMENT_VALIDATION_POSITION_PRICE')) && (float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?',[$dropped['id']]) === 12910.0,'Clarified quote still blocked: '.json_encode($issues($dropped['id'])));
	$db->update('itemopt',['deleted' => 0],['parentid = ?' => $ids['ZZZ-MEDIA-2100'],'clientid = ?' => 500]);
	// Existing quote positions are never rewritten by imports or takeovers.
	$check(array_slice($db->fetchAll('SELECT * FROM quotepos ORDER BY id'),0,count($quoted)) === $quoted,'Existing quote positions changed');
	// The actual change of the option lists 05 -> 09 of the reference machine, modeled with synthetic data: P3 keeps 1,790 and
	// only changes its display group; MAG keeps 6,630, its group and contents with a new title and description; PREM stays in
	// its group, gets IP3 instead of P3 plus ETV (LTA was already included) and 15,270 instead of on request; WVT gets 6,390.
	$realHeader = array_merge($header,['description']);
	$real = function(string $version) use ($hydraulic): array {
		$new = $version === '09'; $m = 'ZZZ-MEDIA-2100'; $pumps = $new ? 'Hydraulik – Kreislaufpumpen' : $hydraulic; $parts = 'Hydraulik – Zubehör';
		$pump = fn(string $code, string $price) => [$m,$pumps,$code,'Pumpe '.$code,$price,'factory','Kreislaufpumpe','','hydraulic_pump','','','',''];
		$part = fn(string $code, string $title, string $price) => [$m,$parts,$code,$title,$price,'accessory','','','','','','',''];
		return array_merge([$pump('P2','1200'),$pump('P3','1790')],$new ? [$pump('IP3','2350')] : [],
			[$part('AF1P','Schmutzfänger AF1P','250'),$part('KFA','Füllarmatur KFA','300'),$part('KCF','Kappenventil KCF','120'),$part('LTA','Leitungsanschluss LTA','160'),$part('ETV','Entlüftungsventil ETV','90')],[
			[$m,'Regelung','FRS','Lüfterregelung FRS','1420','factory','','','','','','',''],
			[$m,$hydraulic,'MAG',$new ? 'Komplettpaket MAG (Standard)' : 'Standard-Komplettpaket MAG','6630','factory','','','','P3; AF1P; FRS; KFA; KCF','','',$new ? 'Pumpe, Filter, Füll- und Regelarmaturen werkseitig montiert' : 'Standardpaket'],
			[$m,$hydraulic,'PREM','Premium-Paket',$new ? '15270' : '-1','factory','','','',$new ? 'IP3; AF1P; LTA; KFA; KCF; ETV' : 'P3; AF1P; LTA; KFA; KCF','','',''],
			[$m,'Zubehör','RP','Externe Bedientafel','310','accessory','','','','','','',''],
			[$m,'Zubehör','WVT','Wartungsvertrag',$new ? '6390' : '-1','service','','','','','','',''],
			[$m,'Zubehör','PIPE','Hydraulische Verrohrung','-1','accessory','','','','','','','']]);
	};
	$importReal = function(string $version) use ($db,$realHeader,$real): array {
		$stream = fopen('php://temp','w+'); foreach(array_merge([$realHeader],$real($version)) as $row) fputcsv($stream,$row,';','"',''); rewind($stream);
		try { return (new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId(500)->importCsv($stream,';'); } finally { fclose($stream); }
	};
	$importReal('05');
	$history = ['pg' => $send('pg','ZZZ-MEDIA-2100',['P3']),'water' => $send('water','ZZZ-MEDIA-2100',['MAG','RP']),'eg' => $send('eg','ZZZ-MEDIA-2100',['PREM','RP','WVT','PIPE'])];
	$historyData = $db->fetchPairs('SELECT id, data FROM shopinquirydata WHERE id IN ('.implode(',',$history).')');
	$realRecord = fn(int $id) => json_decode($historyData[$id],true)['_selection']['bergcold_public']['equipment'];
	$check($realRecord($history['pg'])['totals']['known'] === '14390.0000' && $realRecord($history['water'])['totals']['known'] === '19540.0000' && $realRecord($history['eg'])['totals'] === ['known' => '12910.0000','complete' => false,'currency' => 'EUR']
		&& array_column($realRecord($history['eg'])['selected'],'code') === ['P3','PREM','AF1P','KFA','KCF','LTA','RP','WVT','PIPE'],'Actual list 05 inquiries: '.json_encode(array_column($realRecord($history['eg'])['selected'],'code')));
	$realImport = $importReal('09');
	$check($realImport['created'] === 1 && $realImport['removed'] === 0 && $option('P3')['price'] === '1790.0000' && $option('MAG')['title'] === 'Komplettpaket MAG (Standard)','Actual list 09 import: '.json_encode($realImport));
	foreach($history as $id) $check($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]) === $historyData[$id],'Historical inquiry changed by the list 09 import');
	// P3: continued at the unchanged 1,790 after its display group change, no price note, nothing open.
	$realPg = $take($history['pg']);
	$check($prices($realPg) === [['ZZZ-MEDIA-2100',12600.0,0],['P3',1790.0,1]] && (float)$realPg['quote']['subtotal'] === 14390.0 && !$issues($realPg['id']) && !str_contains($realPg['quote']['notes'],'Angefragt:'),'Actual P3 after the group change: '.json_encode([$prices($realPg),$issues($realPg['id'])]));
	// MAG: continued at 6,630 with today's title and description; the title the customer chose is noted internally.
	$realWater = $take($history['water']); $mag = $realWater['positions']['MAG'];
	$check($prices($realWater) === [['ZZZ-MEDIA-2100',12600.0,0],['MAG',6630.0,1],['RP',310.0,1]] && (float)$realWater['quote']['subtotal'] === 19540.0 && !$issues($realWater['id'])
		&& $mag['title'] === 'Komplettpaket MAG (Standard)' && str_contains($mag['description'],'werkseitig montiert') && $internal($realWater) && !str_contains($mag['description'],'Standard-Komplettpaket')
		&& str_contains($realWater['quote']['notes'],'Ausstattung Komplettpaket MAG (Standard) hieß bei der Anfrage Standard-Komplettpaket MAG (MAG) (6.630,00 EUR).')
		&& str_contains($mag['description'],'Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF, Lüfterregelung FRS'),'Actual MAG after the title change: '.json_encode([$prices($realWater),$issues($realWater['id']),$mag['description']],JSON_UNESCAPED_UNICODE));
	// PREM: the requested version (P3 with LTA, on request) and today's (IP3 and ETV, 15,270) side by side in the internal notes
	// and open, the position text names the requested contents only; WVT stays
	// open at 0 with today's 6,390 as a proposal; the known subtotal stays 12,910 with three open price decisions.
	$realEg = $take($history['eg']); $realPrem = $realEg['quote']['notes'];
	$check($prices($realEg) === [['ZZZ-MEDIA-2100',12600.0,0],['PREM',0.0,1],['RP',310.0,1],['WVT',0.0,1],['PIPE',0.0,1]] && (float)$realEg['quote']['subtotal'] === 12910.0
		&& count(array_filter($issues($realEg['id']),fn($issue) => str_starts_with($issue,'DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED'))) === 3,'Actual premium inquiry after list 09: '.json_encode([$prices($realEg),$issues($realEg['id'])]));
	foreach(['Angefragt: Premium-Paket (PREM) – Preis auf Anfrage','Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF, Leitungsanschluss LTA','Heute: Premium-Paket (PREM) – 15.270,00 EUR','Enthält: Pumpe IP3, Schmutzfänger AF1P, Leitungsanschluss LTA, Füllarmatur KFA, Kappenventil KCF, Entlüftungsventil ETV','Inhalt geändert'] as $part)
		$check(str_contains($realPrem,$part),'Actual premium package ('.$part.'): '.$realPrem);
	$check($realEg['positions']['PREM']['description'] === 'Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF, Leitungsanschluss LTA' && $internal($realEg) && str_contains($realEg['quote']['notes'],'Wartungsvertrag war bei der Anfrage auf Anfrage. Heute gepflegt: 6.390,00 EUR'),'Actual premium or maintenance proposal: '.$realPrem.' / '.$realEg['quote']['notes']);
	// The printed quote without prices names today's MAG and the requested premium contents, but no requested title, no requested
	// or current price and no deviation; the internal notes are not printed. The optional option list of the article (today's
	// catalogue, pdfshowoptions) adds no inquiry detail and, without prices, no amount or price state either.
	Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->view = new Zend_View();
	require_once dirname(__DIR__,2).'/application/modules/sales/controllers/helpers/Positions.php';
	$internalText = 'Angefragt|Heute:|Abweichung|Inhalt geändert|hieß bei der Anfrage|Standard-Komplettpaket|Wartungsvertrag war';
	foreach([[$realWater,0],[$realEg,0],[$realWater,1],[$realEg,1]] as [$printed,$list]) {
		$db->update('quote',['pdfshowprices' => 0,'pdfshowoptions' => $list],['id = ?' => $printed['id']]);
		$pdf = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $printed['id'],'output' => 'file']);
		$text = preg_replace('/\s+/u',' ',shell_exec('pdftotext '.escapeshellarg($pdf['path']).' - 2>/dev/null') ?: '');
		$shown = $printed === $realWater ? ['Komplettpaket MAG (Standard)','werkseitig montiert'] : ['Premium-Paket','Enthält: Pumpe P3, Schmutzfänger AF1P'];
		preg_match_all('/.{0,80}(?:'.$internalText.($list ? '' : '|Pumpe IP3').'|6\.630|15\.270|6\.390|12\.600|EUR|€|auf Anfrage).{0,40}/u',$text,$leaks);
		$check($text !== '' && !array_filter($shown,fn($part) => !str_contains($text,$part)) && !$leaks[0],'Quote PDF without prices shows internal inquiry details or misses the positions (option list '.$list.'): '.json_encode($leaks[0],JSON_UNESCAPED_UNICODE).' '.substr($text,-600));
	}
	// Follow-up questions of the chosen equipment on the same machine and form (restores both).
	require __DIR__.'/selection-questions-db.php';
	// Glycol deliveries with supply data and container quantities on the same machine and form (restores list 09).
	require __DIR__.'/selection-supply-db.php';
	// The printed quote of a premium inquiry with containers in all price and option list combinations, finalization and reprint.
	require __DIR__.'/selection-quote-print-db.php';
	// Back to list 05 for the browser checks (the shop, the takeover and the import of list 09 in tests/ui/inquiry-conversion.py).
	$restored = $importList($list05);
	$check($option('P3')['price'] === '1800.0000' && $option('PREM')['price'] === '-1.0000','List 05 not restored: '.json_encode($restored));
	// List 09 with two glycol deliveries orderable in containers for the browser check of the container number.
	$glycol = array_merge($list09,[['ZZZ-MEDIA-2100','Hydraulik – Wärmeträger','EG20','Ethylenglykol 30 % 20 l','135.80','accessory','Glykolgebinde','1','fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity','','',''],
		['ZZZ-MEDIA-2100','Hydraulik – Wärmeträger','EGK','Ethylenglykol-Konzentrat 20 l','160','accessory','Glykolgebinde','','fluid_supply:ethylene_glycol_water; fluid_concentrate; pack:20l; quantity','','','']]);
	foreach(['05' => $list05,'09' => $list09,'glycol' => $glycol] as $version => $rows) {
		$stream = fopen($work.'/options-'.$version.'.csv','w'); foreach(array_merge([$header],$rows) as $row) fputcsv($stream,$row,';','"',''); fclose($stream);
	}

	// The proposal from the stored editor text: exactly the documented three steps, named changes, nothing stored.
	$text = Admin_Service_InquiryForms::editorText($stored);
	$proposal = Admin_Service_InquiryForms::combineProposal($text);
	$s = $source; $f = fn(array $fields, string $name) => array_values(array_filter($fields,fn($x) => $x['name'] === $name))[0];
	$medium1 = $f($s['1'],'medium'); $medium1['col'] = 6; foreach($medium1['depends']['Wasser/Glykol'] as &$detail) $detail['col'] = 6; unset($detail);
	$lead = $f($s['1'],'einsatzbereich'); $lead['col'] = 6;
	$inputs = array_map(fn($name) => $f($s['1'],$name) + ['col' => 4],['kuehlleistung','vorlauf_temp','umgebung_temp_max']);
	// The missing hydraulic details behind the existing checkbox, with compact help and decimal input (see adjust()).
	$added = fn(string $name, string $label, string $help, string $unit, array $limits) => ['name' => $name,'type' => 'number','label' => $label,'description' => $help,'unit' => $unit,'depends_on' => 'erweitert','depends_value' => '1','attribs' => ['step' => 'any'] + $limits];
	$converted = ['1' => array_merge([$lead,$medium1],$inputs,[$f($s['1'],'erweitert'),$f($s['1'],'spreizung'),$f($s['1'],'differenzdruck'),
		$added('ruecklauf','Rücklauftemperatur','Optional, alternativ zur Spreizung.','°C',[]),$added('volumenstrom','Bekannter Volumenstrom','Nur angeben, wenn der Volumenstrom Ihrer Anlage feststeht.','m³/h',['min' => '0'])]),
		'2' => [$f($s['2'],'bergcold_choice'),$s['3'][0]],
		'3' => array_merge(array_slice($s['4'],0,7),[$f($s['2'],'freitext_optionen')],[$s['4'][7]]),
		'_settings' => json_decode($stored,true)['_settings']];
	$converted['_settings']['selection']['equipment']['step'] = '2';
	$converted['_settings']['selection']['equipment']['hints'] = [$source['_settings']['selection']['equipment']['hints'][0]];
	$converted['_settings']['selection']['hydraulics'] += ['return_field' => 'ruecklauf','flow_field' => 'volumenstrom'];
	$check(json_decode($proposal['fields'],true) === json_decode(json_encode($converted,JSON_UNESCAPED_UNICODE),true),'Template proposal differs from the documented three steps: '.$proposal['fields']);
	// Progress names only where their meaning is certain: operating data, model with equipment in one step, contact details;
	// also under other step keys. Separate model and equipment steps, an unpublished selection or another order get none.
	$names = static fn($fields): array => Shops_Model_FormConfig::stepNames(is_string($fields) ? json_decode($fields,true) : $fields);
	$renamed = json_decode($proposal['fields'],true);
	$renamed = ['betrieb' => $renamed['1'],'wahl' => $renamed['2'],'kontakt' => $renamed['3'],'_settings' => $renamed['_settings']];
	$renamed['_settings']['selection']['step'] = 'betrieb'; $renamed['_settings']['selection']['equipment']['step'] = 'wahl';
	$unpublished = $renamed; $unpublished['_settings']['selection'] = array_diff_key($unpublished['_settings']['selection'],array_flip(['storage','publication_key','catalog_key','catalog_revision','catalog_sha256','configuration_key','configuration_revision','configuration_sha256','configuration_formid']));
	$check($names($proposal['fields']) === ['1' => 'OPERATING','2' => 'SELECTION','3' => 'CONTACT'] && $names($renamed) === ['betrieb' => 'OPERATING','wahl' => 'SELECTION','kontakt' => 'CONTACT']
		&& $names($stored) === [] && $names($unpublished) === [],'Progress step names: '.json_encode([$names($proposal['fields']),$names($renamed),$names($stored),$names($unpublished)]));
	$check($proposal['changes'] === [['PROPOSAL_MOVED','ausstattung','3','2','bergcold_choice'],['PROPOSAL_SETTING','3','2'],['PROPOSAL_REMOVED','3'],['PROPOSAL_RENAMED','4','3'],
		['PROPOSAL_ORDER','1','einsatzbereich, medium, kuehlleistung, vorlauf_temp, umgebung_temp_max, erweitert, spreizung, differenzdruck'],
		['PROPOSAL_COLUMNS','1','einsatzbereich 6, medium 6, glykol_typ 6, glykol_anteil 6, kuehlleistung 4, vorlauf_temp 4, umgebung_temp_max 4'],
		['PROPOSAL_QUESTION_REQUIRED','pumpe','Pumpe gewünscht','2'],['PROPOSAL_QUESTION','geraeuschreduktion','Geräuschreduktion','2'],
		['PROPOSAL_HINT_REQUIRED','pumpe',$hydraulic.', Pumpenausführung'],['PROPOSAL_HINT_REMOVED','geraeuschreduktion','Zubehör'],
		['PROPOSAL_TEXT','freitext_optionen','Besondere Hinweise','2','3','privacy'],['PROPOSAL_HYDRAULICS','1','ruecklauf, volumenstrom','erweitert']],'Template changes not named: '.json_encode($proposal['changes'],JSON_UNESCAPED_UNICODE));
	// Key order, value types, "0" keys and the label-keyed dependency stay as written; only the documented values change.
	$check(str_contains($proposal['fields'],'"default": "0"') && str_contains($proposal['fields'],'"Wasser/Glykol": [') && str_contains($proposal['fields'],'"min": -10,') && str_contains($proposal['fields'],'"automatic_quote": false'),'Proposal changed types, keys or the automatic quote');
	// Option objects with the keys "0" and "1" stay objects (the stored source above was written by the selection binding).
	$objects = Admin_Service_InquiryForms::combineProposal(json_encode($source,JSON_UNESCAPED_UNICODE))['fields'];
	$check(str_contains($objects,'"0": "Wasser",') && str_contains($objects,'"0": "Nein",') === false && str_contains($objects,'"1": "Wasser/Glykol"'),'Option keys "0"/"1" not kept as object');
	$protected = function(string $json): string { $c = json_decode($json,true); unset($c['_settings']['selection']['equipment']['step'],$c['_settings']['selection']['equipment']['hints'],$c['_settings']['selection']['hydraulics']); return json_encode($c['_settings']); };
	$check($protected($proposal['fields']) === $protected($stored),'Protected settings changed by the proposal (types or order)');
	$forms = new Admin_Service_InquiryForms();
	try { $forms->check($proposal['fields'],$stored); } catch(Admin_Service_InquiryFormsException $e) { $check(false,'Template proposal not saveable: '.json_encode($e->errors)); }
	$checked = json_decode($forms->check($proposal['fields'],$stored),true);
	$check(Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize($checked),$checked['_settings']['selection'])['equipment']['step'] === '2','Converted form rejected by the selection contract');
	$check($loadForm($form)['fields'] === $stored && $forms->load($adminSite,$form)['template'],'Proposal stored something or template not offered');
	// The same text with CRLF line breaks (as browsers submit it) gives the same proposal.
	$check(Admin_Service_InquiryForms::combineProposal(str_replace("\n","\r\n",$text))['fields'] === $proposal['fields'],'CRLF editor text changed the proposal');

	// Unclear cases stay for a decision: unknown fields are kept, a question with dependent fields, two free texts and a hint field
	// outside the model step are not removed or moved; named steps keep their names; another four-step form is not affected.
	$variant = function(callable $change) use ($source) { $c = $source; $change($c); $p = Admin_Service_InquiryForms::combineProposal(json_encode($c,JSON_UNESCAPED_UNICODE)); return [json_decode($p['fields'],true),$p['changes']]; };
	[$c,$changes] = $variant(function(&$c) { array_splice($c['1'],2,0,[['name' => 'aufstellort','type' => 'text','label' => 'Aufstellort']]); $c['2'][] = ['name' => 'anlage_alt','type' => 'text','label' => 'Bestehende Anlage']; });
	$check(array_column($c['1'],'name') === ['einsatzbereich','medium','kuehlleistung','vorlauf_temp','umgebung_temp_max','aufstellort','erweitert','spreizung','differenzdruck','ruecklauf','volumenstrom'] && in_array('anlage_alt',array_column($c['2'],'name'),true) && end($changes) === ['PROPOSAL_OTHERS','2','anlage_alt'],'Unknown fields lost or not offered for a decision: '.json_encode($changes,JSON_UNESCAPED_UNICODE));
	[$c,$changes] = $variant(function(&$c) { $c['2'][0]['depends'] = ['Ja' => [['name' => 'pumpe_typ','type' => 'text','label' => 'Pumpentyp']]]; });
	$check(array_column($c['2'],'name') === ['pumpe','bergcold_choice','ausstattung'] && count($c['_settings']['selection']['equipment']['hints']) === 2 && !in_array('PROPOSAL_QUESTION_REQUIRED',array_column($changes,0),true) && end($changes) === ['PROPOSAL_OTHERS','2','pumpe'],'Question with dependent fields removed: '.json_encode($changes,JSON_UNESCAPED_UNICODE));
	[$c,$changes] = $variant(function(&$c) { array_splice($c['2'],3,0,[['name' => 'anmerkung','type' => 'textarea','label' => 'Anmerkung']]); });
	$check(array_column($c['2'],'name') === ['freitext_optionen','anmerkung','bergcold_choice','ausstattung'] && !in_array('PROPOSAL_TEXT',array_column($changes,0),true) && end($changes) === ['PROPOSAL_OTHERS','2','freitext_optionen, anmerkung'],'Two free texts assigned without a decision');
	[$c,$changes] = $variant(function(&$c) { $c['2'] = array_values(array_filter($c['2'],fn($x) => $x['name'] !== 'geraeuschreduktion')); array_splice($c['1'],1,0,[['name' => 'geraeuschreduktion','type' => 'select','label' => 'Geräuschreduktion','options' => ['0' => 'Nein','1' => 'Ja']]]); });
	$check(in_array('geraeuschreduktion',array_column($c['1'],'name'),true) && count($c['_settings']['selection']['equipment']['hints']) === 2 && !in_array(['PROPOSAL_HINT_REMOVED','geraeuschreduktion','Zubehör'],$changes,true),'Hint of an operating data question removed');
	$named = $source; $named = ['betrieb' => $named['1'],'modell' => $named['2'],'ausstattung' => $named['3'],'kontakt' => $named['4'],'_settings' => $named['_settings']];
	$named['_settings']['selection']['step'] = 'betrieb'; $named['_settings']['selection']['equipment']['step'] = 'ausstattung';
	$c = json_decode(Admin_Service_InquiryForms::combineProposal(json_encode($named,JSON_UNESCAPED_UNICODE))['fields'],true);
	$check(array_keys($c) === ['betrieb','modell','kontakt','_settings'] && $c['_settings']['selection']['equipment']['step'] === 'modell' && array_column($c['kontakt'],'name')[7] === 'freitext_optionen','Named steps renamed or template not applied');
	// Forms without a medium keep the simple proposal (see inquiry-form-admin-db.php); an already converted text has no proposal.
	try { Admin_Service_InquiryForms::combineProposal($proposal['fields']); $check(false,'Proposal offered for the converted form'); } catch(Admin_Service_InquiryFormsException $e) { $check($e->errors === [['PROPOSAL_NONE']],'Unclear refusal'); }

	// Missing field settings: the documented three steps need no further proposal. A four-step source with contact fields at full
	// width, no decimal steps, a preset glycol type and no hydraulic fields gets them together with the combination; an already
	// three-step form only the missing ones, never combined again; unclear contact pairs keep and name their widths.
	$none = function(string $text, string $message) use ($check) { try { Admin_Service_InquiryForms::proposal($text); $check(false,$message); } catch(Admin_Service_InquiryFormsException $e) { $check($e->errors === [['PROPOSAL_NONE']],'Unclear refusal: '.$message); } };
	$none($proposal['fields'],'Field proposal offered for the complete three-step form');
	$strip = function(array $c, string $contact = '') {
		$decimal = function(array &$field) { if(in_array($field['name'],['kuehlleistung','vorlauf_temp','umgebung_temp_max','glykol_anteil'],true)) unset($field['attribs']['step']); };
		foreach($c['1'] as &$field) {
			$decimal($field);
			if($field['name'] === 'medium') foreach($field['depends']['Wasser/Glykol'] as &$detail) { $decimal($detail); if($detail['name'] === 'glykol_typ') { unset($detail['options']['']); $detail['default'] = 'eg'; } }
			unset($detail);
		}
		unset($field);
		$c['1'] = array_values(array_filter($c['1'],fn($x) => !in_array($x['name'],['erweitert','spreizung','differenzdruck','ruecklauf','volumenstrom'],true)));
		unset($c['_settings']['selection']['hydraulics']);
		if($contact !== '') foreach($c[$contact] as &$field) unset($field['col']);
		return $c;
	};
	$added = ['PROPOSAL_HYDRAULICS','1','spreizung, ruecklauf, volumenstrom, differenzdruck','erweitert'];
	$wide = Admin_Service_InquiryForms::proposal(json_encode($strip($source,'4'),JSON_UNESCAPED_UNICODE));
	$check(array_slice($wide['changes'],-4) === [['PROPOSAL_DECIMAL','kuehlleistung, vorlauf_temp, umgebung_temp_max, glykol_anteil'],['PROPOSAL_CHOICE_DEFAULT','glykol_typ','Bitte wählen','eg'],
		['PROPOSAL_COLUMNS','3','firma 6, ansprechpartner 6, email 6, telefon 6, plz 4, stadt 8'],$added] && $wide['changes'][0][0] === 'PROPOSAL_MOVED','Four-step full-width proposal: '.json_encode($wide['changes'],JSON_UNESCAPED_UNICODE));
	$w = json_decode($wide['fields'],true); $byName = fn(array $fields) => array_column($fields,null,'name');
	$check(array_keys($w) === [1,2,3,'_settings'] && array_column($byName($w['3']),'col','name') === ['firma' => 6,'ansprechpartner' => 6,'email' => 6,'telefon' => 6,'plz' => 4,'stadt' => 8]
		&& array_slice(array_column($w['1'],'name'),-5) === ['erweitert','spreizung','ruecklauf','volumenstrom','differenzdruck'] && $byName($w['1'])['spreizung']['col'] === 6 && $byName($w['1'])['erweitert']['type'] === 'checkbox'
		&& $w['_settings']['selection']['hydraulics'] === ['spread_field' => 'spreizung','return_field' => 'ruecklauf','flow_field' => 'volumenstrom','pressure_field' => 'differenzdruck'],'Four-step full-width result: '.$wide['fields']);
	try { $forms->check($wide['fields'],$stored); } catch(Admin_Service_InquiryFormsException $e) { $check(false,'Full-width proposal not saveable: '.json_encode($e->errors)); }
	$none($wide['fields'],'Proposal offered again after the full-width conversion');
	// Unclear pairs: two e-mail fields, postcode and city apart; company and person stay a clear pair.
	$unclear = $strip($source,'4'); array_splice($unclear['4'],3,0,[['name' => 'mail','type' => 'email','label' => 'Zweite E-Mail']]); array_splice($unclear['4'],6,0,[['name' => 'strasse','type' => 'text','label' => 'Straße']]);
	$u = Admin_Service_InquiryForms::proposal(json_encode($unclear,JSON_UNESCAPED_UNICODE)); $cols = array_column($byName(json_decode($u['fields'],true)['3']),'col','name');
	$check($cols === ['firma' => 6,'ansprechpartner' => 6] && in_array(['PROPOSAL_COLUMNS_KEPT','3','email 12, mail 12, telefon 12, plz 12, stadt 12'],$u['changes'],true),'Unclear contact pairs changed or not named: '.json_encode($u['changes'],JSON_UNESCAPED_UNICODE));
	// The three-step form: only the missing settings, steps, contact columns and bindings stay; English labels for an English form.
	$three = $strip(json_decode($proposal['fields'],true));
	$t = Admin_Service_InquiryForms::proposal(json_encode($three,JSON_UNESCAPED_UNICODE)); $adjusted = json_decode($t['fields'],true);
	$check($t['changes'] === [['PROPOSAL_DECIMAL','kuehlleistung, vorlauf_temp, umgebung_temp_max, glykol_anteil'],['PROPOSAL_CHOICE_DEFAULT','glykol_typ','Bitte wählen','eg'],$added]
		&& array_keys($adjusted) === [1,2,3,'_settings'] && $adjusted['2'] === $three['2'] && $adjusted['3'] === $three['3'] && $adjusted['_settings']['selection']['equipment'] === $three['_settings']['selection']['equipment'],'Three-step field proposal: '.json_encode($t['changes'],JSON_UNESCAPED_UNICODE));
	$type = $byName($byName($adjusted['1'])['medium']['depends']['Wasser/Glykol'])['glykol_typ'];
	$check(array_keys($type['options']) === ['','eg','pg'] && !isset($type['default']) && $byName($adjusted['1'])['kuehlleistung']['attribs'] === ['min' => 1,'max' => 1000,'step' => 'any'],'Neutral glycol choice or decimal step: '.json_encode($type,JSON_UNESCAPED_UNICODE));
	try { $forms->check($t['fields'],$stored); } catch(Admin_Service_InquiryFormsException $e) { $check(false,'Three-step field proposal not saveable: '.json_encode($e->errors)); }
	$none($t['fields'],'Proposal offered again after the field adjustments');
	$english = json_decode(Admin_Service_InquiryForms::proposal(json_encode($three,JSON_UNESCAPED_UNICODE),'en')['fields'],true);
	$check($byName($english['1'])['spreizung']['label'] === 'Temperature difference' && $byName($byName($english['1'])['medium']['depends']['Wasser/Glykol'])['glykol_typ']['options'][''] === 'Please choose','English proposal labels');

	// The adjusted form in use: decimal comma and point (20.5 kW, 7.5 °C) without rounded substitutes; no glycol without a known
	// type or share (the manual inquiry stays possible), water drops the glycol answers; the hydraulic details reach the design.
	$definitions = []; foreach(Shops_Model_FormConfig::normalize($adjusted) as $fields) foreach($fields as $field) $definitions[$field['name']] = $field;
	$settingsOf = Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize($adjusted),$adjusted['_settings']['selection']);
	$operating = function(array $post) use ($adjusted,$definitions,$settingsOf) {
		$form = new Shops_Form_DynamicForm($adjusted,'1');
		if(!$form->isValid($post + ['einsatzbereich' => '0','umgebung_temp_max' => '35'])) return ['errors' => array_keys($form->getErrors())];
		$values = $form->getFilteredValues();
		return ['values' => $values,'inputs' => Shops_Service_InquirySelection::coolingInputs($definitions,$settingsOf,$values)];
	};
	foreach([['20,5','7,5'],['20.5','7.5']] as [$kw,$supply]) {
		$used = $operating(['kuehlleistung' => $kw,'vorlauf_temp' => $supply,'medium' => '0']);
		$normalized = Items_Service_BergcoldSelection::inputs($used['inputs'] ?? [],true);
		$check($used['inputs']['required_cooling_kW'] === '20.5' && $used['inputs']['water_outlet_degC'] === '7.5' && (float)$normalized['required_cooling_kW'] === 20.5 && (float)$normalized['water_outlet_degC'] === 7.5,'Decimal input '.$kw.' / '.$supply.': '.json_encode([$used,$normalized]));
	}
	$decimal = $public(['water_outlet_degC' => '7.5','ambient_degC' => '35','required_cooling_kW' => '20.5']);
	$check($decimal['candidates'] && abs($decimal['candidates'][0]['cooling_capacity_kW'] - $decimal['candidates'][0]['deviation_kW'] - 20.5) < 1e-9 && $decimal['candidates'][0]['hydraulics']['supply_degC'] === 7.5,'Decimal operating point not used as stated');
	$check($operating(['kuehlleistung' => '20','vorlauf_temp' => '10','medium' => '1','glykol_typ' => '','glykol_anteil' => '30'])['errors'] === ['glykol_typ'],'Glycol type without choice accepted');
	$definitions['glykol_typ']['options']['other'] = 'Andere'; $other = $settingsOf; $values = ['kuehlleistung' => '20','vorlauf_temp' => '10','umgebung_temp_max' => '35','medium' => '1','glykol_typ' => 'other','glykol_anteil' => '30'];
	$check(Shops_Service_InquirySelection::coolingInputs($definitions,$other,$values) === null && Shops_Service_InquirySelection::coolingInputs($definitions,$other,['glykol_typ' => 'eg','glykol_anteil' => ''] + $values) === null,'Glycol without a known type or share assumed');
	$water = $operating(['kuehlleistung' => '20','vorlauf_temp' => '10','medium' => '0','glykol_typ' => 'eg','glykol_anteil' => '30','erweitert' => '','differenzdruck' => '2']);
	$check(!isset($water['values']['glykol_typ']) && !isset($water['values']['glykol_anteil']) && !isset($water['values']['differenzdruck']) && $water['inputs'] === ['water_outlet_degC' => '10','ambient_degC' => '35','required_cooling_kW' => '20'],'Hidden glycol or hydraulic answers used: '.json_encode($water));
	$advanced = $operating(['kuehlleistung' => '20','vorlauf_temp' => '10','medium' => '0','erweitert' => '1','spreizung' => '','ruecklauf' => '','volumenstrom' => '','differenzdruck' => '2,0']);
	$check(($advanced['inputs']['external_pressure_bar'] ?? null) === '2.0' && !isset($advanced['inputs']['temperature_spread_K']),'Advanced hydraulic details not passed on: '.json_encode($advanced));
	// Profile values of the reference profile (5 K, range 3 to 8 K) for water at 10 °C and 20 kW: return 15 °C; limits; contradictions;
	// demand and machine flow apart; an elevated flow keeps the existing hint; 2 bar suggests P3 (about 2.5 bar), above that no P3.
	$h = fn(array $extra) => $public($point + $extra)['candidates'][1]['hydraulics'];
	$standard = $h([]);
	$check((float)$standard['return_degC'] === 15.0 && $standard['temperature_spread_K'] == ['value' => 5,'source' => 'profile_default','min' => 3,'max' => 8] && $standard['required']['volume_flow_m3_h'] !== $standard['machine']['volume_flow_m3_h'],'Reference profile default: '.json_encode($standard));
	foreach(['3' => false,'8' => false,'2.9' => true,'8.5' => true] as $spread => $outside) $check(in_array('temperature_spread_outside_design_range',$h(['temperature_spread_K' => (string)$spread])['hints'],true) === $outside,'Spread limit '.$spread);
	$check($h(['temperature_spread_K' => '5','return_degC' => '17']) === ['status' => 'unavailable','notice' => 'contradictory'] && $h(['temperature_spread_K' => '5','return_degC' => '15'])['status'] === 'calculated','Contradictory details not marked');
	$high = $h(['volume_flow_m3_h' => '12']);
	$check($high['required']['known'] && $high['flow_status'] === 'above' && in_array('hydraulic_adjustment_required',$high['hints'],true) && $high['machine']['volume_flow_m3_h'] < 12,'Elevated flow without the existing hint: '.json_encode($high));
	$candidate = $public($point + ['external_pressure_bar' => '2'])['candidates'][1]; $pumps = $candidate['hydraulics']['pumps'];
	$classes = array_column($pumps['classes'],'available_pressure_bar','pressure_class');
	$check($pumps['suggested_class'] === 'P3' && abs($classes['P3'] - 2.5) < 1e-9,'2 bar does not suggest P3 with about 2.5 bar: '.json_encode($pumps));
	$fit = function(array $candidate) use ($offerOf) { $offer = Shops_Service_SelectionEquipment::technical($offerOf($candidate,'water'),$candidate['hydraulics']); return array_merge(...array_map(fn($g) => array_column($g['options'],null,'code'),$offer['groups']))['P3']; };
	$check($fit($candidate)['pump']['fit'] === 'suggested','P3 not suggested at 2 bar');
	$above = $public($point + ['external_pressure_bar' => '3'])['candidates'][1];
	$check($above['hydraulics']['pumps']['suggested_class'] === 'P5' && $fit($above)['pump']['fit'] === 'low' && !$fit($above)['recommended'],'P3 recommended above its target: '.json_encode($above['hydraulics']['pumps']['suggested_class']));

	// Real administration, shop and quote checks (tests/ui/inquiry-conversion.py) on exactly this stored four-step form.
	file_put_contents($work.'/selection-media-public.json',json_encode(['siteA' => $adminSite,'siteB' => $adminSite,'formid' => $form,'formB' => $form,'machines' => $ids,'expected' => $expected,'converted' => $proposal['fields'],'protected' => $protected($stored),'source' => $stored],JSON_UNESCAPED_UNICODE));
	echo "PASS: four-step cooling form with heat transfer medium bound to synthetic machines with unique glycol and hydraulic profiles; water, ethylene and propylene glycol at 20 kW / 10 °C / 35 °C / 5 K against independent values; older inquiries after the option list 09 import (stored choice and proof unchanged, open form back to review, P3 continued after a pure group change, PREM documented and today's version side by side, ambiguous, removed, unit, technical and unavailable cases open, no twin or foreign mapping, wishes kept without options, staff decisions kept), the actual 05 -> 09 change (P3 at 1,790 after its group change, renamed MAG at 6,630 with the requested title, PREM with P3 and LTA open next to today's IP3, ETV and 15,270, WVT only proposed at 6,390) and list 09 quotes 14,390 / 27,870 / 34,570; three-step template proposal with named changes, unclear cases kept, nothing stored; missing field settings proposed for a full-width four-step and a three-step form (decimal input, neutral glycol choice, contact pairs, hydraulic details) without a further proposal; decimal comma and point, no assumed glycol, profile spread 5 K with limits 3 and 8 K, contradictions, elevated flow, P3 at 2 bar and none above\n";
})();
