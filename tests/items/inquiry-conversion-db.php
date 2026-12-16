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

	// Three synthetic machines (1, 2 and 4 compressors of the synthetic reference model) with own SKUs, so no profile of other tests applies.
	// Titles without the refrigerant, so the administration search for it also keeps those 45 machines.
	$machines = ['ZZZ-MEDIA-2100' => ['Synthetic chiller 2100',1,'12600.0000',null],'ZZZ-MEDIA-2200' => ['Synthetic chiller 2200',2,'8540.0000','7686.0000'],'ZZZ-MEDIA-2400' => ['Synthetic chiller 2400',4,'31500.0000',null]];
	$compressor = $db->fetchOne("SELECT a.description FROM itematr a JOIN item i ON i.id = a.parentid WHERE i.sku = 'ZZZ-SELECTION-03' AND i.clientid = 500 AND a.title = 'Verdichtermodell' AND a.deleted = 0");
	$ids = [];
	foreach($machines as $sku => [$title,$count,$price,$special]) {
		$db->insert('item',['clientid' => 500,'catid' => 0,'sku' => $sku,'manufacturersku' => $sku,'title' => $title,'shopid' => $adminSite,'shopcatid' => $category,'shopenabled' => 1,'price' => $price,'specialprice' => $special,'currency' => 'EUR']);
		$ids[$sku] = (int)$db->lastInsertId();
	}
	bergcoldImportAttributes(array_map(fn($m) => [$compressor,(string)$m[1],'1','R454B'],$machines));
	$skus = array_keys($machines);

	// Maintained option data of the 2100 machine at the reference prices (-1 = on request); packages, exclusions and requirements.
	$header = ['parentsku','set','sku','title','price','deliverymode','configgroup','recommended','technicalref','includes','excludes','requires'];
	$hydraulic = 'Hydraulik – Pumpen und Pakete';
	$options = [
		['ZZZ-MEDIA-2100',$hydraulic,'P2','Pumpe P2','1200','factory','Pumpenausführung','','hydraulic_pump','','',''],
		['ZZZ-MEDIA-2100',$hydraulic,'P3','Pumpe P3','1800','factory','Pumpenausführung','','hydraulic_pump','','',''],
		['ZZZ-MEDIA-2100',$hydraulic,'P5','Pumpe P5','2100','factory','Pumpenausführung','','hydraulic_pump','','',''],
		['ZZZ-MEDIA-2100',$hydraulic,'AF1P','Schmutzfänger AF1P','250','accessory','','','','','',''],
		['ZZZ-MEDIA-2100',$hydraulic,'KFA','Füllarmatur KFA','300','accessory','Füllarmatur','','','','',''],
		['ZZZ-MEDIA-2100',$hydraulic,'KFB','Füllarmatur KFB','350','accessory','Füllarmatur','','','','',''],
		['ZZZ-MEDIA-2100',$hydraulic,'KCF','Kappenventil KCF','120','accessory','','','','','',''],
		['ZZZ-MEDIA-2100','Regelung','DR','Druckregelung','0','','Lüfterregelung','','','','',''],
		['ZZZ-MEDIA-2100','Regelung','FRS','Lüfterregelung FRS','1420','factory','Lüfterregelung','','','','',''],
		['ZZZ-MEDIA-2100','Regelung','FEC','EC-Verflüssigerlüfter','5210','factory','','','','','FRS',''],
		['ZZZ-MEDIA-2100','Pakete','MAG','Standard-Komplettpaket MAG','6630','factory','','','','P3; AF1P; FRS; KFA; KCF','',''],
		['ZZZ-MEDIA-2100','Pakete','PREM','Premium-Paket','-1','factory','','','','P3; AF1P; KFA; KCF','',''],
		['ZZZ-MEDIA-2100','Zubehör','RP','Externe Bedientafel','310','accessory','','','','','',''],
		['ZZZ-MEDIA-2100','Zubehör','WVT','Wartungsvertrag','-1','service','','','','','',''],
		['ZZZ-MEDIA-2100','Zubehör','PIPE','Hydraulische Verrohrung','-1','accessory','','','','','',''],
		['ZZZ-MEDIA-2100','Zubehör','EHE','Elektroheizung','500','accessory','','','','','','P2 | P3 | P5'],
	];
	$stream = fopen('php://temp','w+'); foreach(array_merge([$header],$options) as $row) fputcsv($stream,$row,';','"',''); rewind($stream);
	try { $imported = (new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId(500)->importCsv($stream,';'); } finally { fclose($stream); }
	$check($imported['created'] === count($options),'Reference option data not imported: '.json_encode($imported));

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
	$water = $public($medium(null)); $reference = [];
	foreach($water['candidates'] as $candidate) $reference[$candidate['machine']['sku']] = $candidate['cooling_capacity_kW'];
	$check(array_keys($reference) === $skus && abs($reference['ZZZ-MEDIA-2200'] - 2 * $reference['ZZZ-MEDIA-2100']) < 1e-6,'Water recommendations of the synthetic machines: '.json_encode($reference));
	$expected = [];
	foreach(['water' => null,'ethylene_glycol_water' => 'ethylene_glycol_water','propylene_glycol_water' => 'propylene_glycol_water'] as $case => $mixture) {
		$result = $public($medium($mixture));
		$first = $result['candidates'][0];
		$capacity = $reference['ZZZ-MEDIA-2100'] * ($factors[$mixture] ?? 1.0);
		$check(count($result['candidates']) === 3 && $first['machine']['sku'] === 'ZZZ-MEDIA-2100' && abs($first['cooling_capacity_kW'] - $capacity) < 1e-9 && abs($first['deviation_kW'] - ($capacity - 20)) < 1e-9,'Corrected capacity or reserve for '.$case.': '.json_encode($first));
		$check($mixture === null ? !isset($first['fluid']) : ($first['fluid']['mixture'] === $mixture && (float)$first['fluid']['concentration_percent'] === 30.0 && $first['fluid']['reference_cooling_capacity_kW'] === $reference['ZZZ-MEDIA-2100']),'Medium of '.$case.' not applied (or fallback to water): '.json_encode($first['fluid'] ?? null));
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

	// The proposal from the stored editor text: exactly the documented three steps, named changes, nothing stored.
	$text = Admin_Service_InquiryForms::editorText($stored);
	$proposal = Admin_Service_InquiryForms::combineProposal($text);
	$s = $source; $f = fn(array $fields, string $name) => array_values(array_filter($fields,fn($x) => $x['name'] === $name))[0];
	$medium1 = $f($s['1'],'medium'); $medium1['col'] = 6; foreach($medium1['depends']['Wasser/Glykol'] as &$detail) $detail['col'] = 6; unset($detail);
	$lead = $f($s['1'],'einsatzbereich'); $lead['col'] = 6;
	$inputs = array_map(fn($name) => $f($s['1'],$name) + ['col' => 4],['kuehlleistung','vorlauf_temp','umgebung_temp_max']);
	$converted = ['1' => array_merge([$lead,$medium1],$inputs,[$f($s['1'],'erweitert'),$f($s['1'],'spreizung'),$f($s['1'],'differenzdruck')]),
		'2' => [$f($s['2'],'bergcold_choice'),$s['3'][0]],
		'3' => array_merge(array_slice($s['4'],0,7),[$f($s['2'],'freitext_optionen')],[$s['4'][7]]),
		'_settings' => json_decode($stored,true)['_settings']];
	$converted['_settings']['selection']['equipment']['step'] = '2';
	$converted['_settings']['selection']['equipment']['hints'] = [$source['_settings']['selection']['equipment']['hints'][0]];
	$check(json_decode($proposal['fields'],true) === json_decode(json_encode($converted,JSON_UNESCAPED_UNICODE),true),'Template proposal differs from the documented three steps: '.$proposal['fields']);
	$check($proposal['changes'] === [['PROPOSAL_MOVED','ausstattung','3','2','bergcold_choice'],['PROPOSAL_SETTING','3','2'],['PROPOSAL_REMOVED','3'],['PROPOSAL_RENAMED','4','3'],
		['PROPOSAL_ORDER','1','einsatzbereich, medium, kuehlleistung, vorlauf_temp, umgebung_temp_max, erweitert, spreizung, differenzdruck'],
		['PROPOSAL_COLUMNS','1','einsatzbereich 6, medium 6, glykol_typ 6, glykol_anteil 6, kuehlleistung 4, vorlauf_temp 4, umgebung_temp_max 4'],
		['PROPOSAL_QUESTION_REQUIRED','pumpe','Pumpe gewünscht','2'],['PROPOSAL_QUESTION','geraeuschreduktion','Geräuschreduktion','2'],
		['PROPOSAL_HINT_REQUIRED','pumpe',$hydraulic.', Pumpenausführung'],['PROPOSAL_HINT_REMOVED','geraeuschreduktion','Zubehör'],
		['PROPOSAL_TEXT','freitext_optionen','Besondere Hinweise','2','3','privacy']],'Template changes not named: '.json_encode($proposal['changes'],JSON_UNESCAPED_UNICODE));
	// Key order, value types, "0" keys and the label-keyed dependency stay as written; only the documented values change.
	$check(str_contains($proposal['fields'],'"default": "0"') && str_contains($proposal['fields'],'"Wasser/Glykol": [') && str_contains($proposal['fields'],'"min": -10,') && str_contains($proposal['fields'],'"automatic_quote": false'),'Proposal changed types, keys or the automatic quote');
	// Option objects with the keys "0" and "1" stay objects (the stored source above was written by the selection binding).
	$objects = Admin_Service_InquiryForms::combineProposal(json_encode($source,JSON_UNESCAPED_UNICODE))['fields'];
	$check(str_contains($objects,'"0": "Wasser",') && str_contains($objects,'"0": "Nein",') === false && str_contains($objects,'"1": "Wasser/Glykol"'),'Option keys "0"/"1" not kept as object');
	$protected = function(string $json): string { $c = json_decode($json,true); unset($c['_settings']['selection']['equipment']['step'],$c['_settings']['selection']['equipment']['hints']); return json_encode($c['_settings']); };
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
	$check(array_column($c['1'],'name') === ['einsatzbereich','medium','kuehlleistung','vorlauf_temp','umgebung_temp_max','aufstellort','erweitert','spreizung','differenzdruck'] && in_array('anlage_alt',array_column($c['2'],'name'),true) && end($changes) === ['PROPOSAL_OTHERS','2','anlage_alt'],'Unknown fields lost or not offered for a decision: '.json_encode($changes,JSON_UNESCAPED_UNICODE));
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

	// Real administration, shop and quote checks (tests/ui/inquiry-conversion.py) on exactly this stored four-step form.
	file_put_contents($work.'/selection-media-public.json',json_encode(['siteA' => $adminSite,'siteB' => $adminSite,'formid' => $form,'formB' => $form,'machines' => $ids,'expected' => $expected,'converted' => $proposal['fields'],'protected' => $protected($stored),'source' => $stored],JSON_UNESCAPED_UNICODE));
	echo "PASS: four-step cooling form with heat transfer medium bound to synthetic machines with unique glycol and hydraulic profiles; water, ethylene and propylene glycol at 20 kW / 10 °C / 35 °C / 5 K against independent values; three-step template proposal with named changes, unclear cases kept, nothing stored\n";
})();
