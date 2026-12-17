<?php

// Follow-up questions of the chosen equipment (included by inquiry-conversion-db.php with its list 09 machine and form): typed
// features in the technical reference of the options, the configured questions per feature, one check per feature also through
// package contents, versions that differ from the calculated base unit, the documented answers and open points, the summary, the
// quote takeover and its printed text without prices. Options without features keep everything as before.
(function() use ($db,$check,$form,$loadForm,$stored,$public,$medium,$mixtures,$answers,$offerOf,$equipmentSettings,$adapter,$customer,$adminSite,$scope,$take,$realHeader,$real,$option) {
	$m = 'ZZZ-MEDIA-2100';
	$import = function(array $rows) use ($db,$realHeader): array {
		technicalContext(50,500);
		$stream = fopen('php://temp','w+'); foreach(array_merge([$realHeader],$rows) as $row) fputcsv($stream,$row,';','"',''); rewind($stream);
		try { return (new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId(500)->importCsv($stream,';'); } finally { fclose($stream); }
	};
	// List 09 with maintained features: winter on LTA (renamed, also part of PREM), piping on PIPE, service on WVT and on IBN
	// (part of MAG), a refrigerant and a water-cooled version. Only the technical reference carries the effect.
	$features = ['PREM' => 'hydraulic_pump:IP3','LTA' => 'winter','PIPE' => 'piping','WVT' => 'service','IBN' => 'service','R513' => 'refrigerant:R513A','WCC' => 'water_cooled'];
	$list = function(array $features) use ($real,$m): array {
		$rows = array_merge($real('09'),[[$m,'Zubehör','IBN','Inbetriebnahme vor Ort','-1','service','','','','','','',''],
			[$m,'Ausführung','R513','Kältemittel R513A','-1','factory','Kältemittel','','','','','',''],[$m,'Ausführung','WCC','Wassergekühlter Verflüssiger','-1','factory','','','','','','','']]);
		foreach($rows as &$row) {
			if(isset($features[$row[2]])) $row[8] = $features[$row[2]];
			if($row[2] === 'LTA') $row[3] = 'Winterregelung LTA';
			if($row[2] === 'MAG') $row[9] .= '; IBN';
		}
		return $rows;
	};
	$withFeatures = $list($features);
	$imported = $import($withFeatures);
	$check($option('LTA')['technicalref'] === 'winter' && $option('R513')['technicalref'] === 'refrigerant:R513A' && $option('P3')['technicalref'] === 'hydraulic_pump','Features not imported: '.json_encode($imported));
	// Several references in one cell: normalized; unknown, repeated or contradictory entries are rejected with row and field.
	$combined = $withFeatures; foreach($combined as &$row) if($row[2] === 'P3') $row[8] = 'hydraulic_pump ;winter'; unset($row);
	$import($combined);
	$check($option('P3')['technicalref'] === 'hydraulic_pump; winter','Several technical references not normalized: '.$option('P3')['technicalref']);
	foreach(['winter; winter','winter:LTA','refrigerant','refrigerant:kalt','hydraulic_pump; fluid_supply:propylene_glycol_water','frost','winter, piping'] as $invalid) {
		$rows = $withFeatures; foreach($rows as $n => $row) if($row[2] === 'PIPE') { $rows[$n][8] = $invalid; $line = $n + 2; }
		try { $import($rows); $check(false,'Invalid feature imported: '.$invalid); }
		catch(Items_Service_ImportValidation $e) { $errors = $e->report()['errors']; $check(count($errors) === 1 && $errors[0]['field'] === 'technicalref' && $errors[0]['reason'] === 'option_reference' && (int)$errors[0]['physicalLine'] === $line && $errors[0]['identifier'] === 'PIPE','Invalid feature error: '.$invalid.' '.json_encode($errors)); }
	}
	$import($withFeatures);
	$check($option('P3')['technicalref'] === 'hydraulic_pump' && $option('PIPE')['technicalref'] === 'piping','Rejected feature imports changed data');
	// A missing technical reference column keeps the features; the editor saves one field with the same checks.
	$withoutColumn = array_map(fn($row) => array_values(array_diff_key($row,[8 => true])),array_merge([$realHeader],$withFeatures));
	$stream = fopen('php://temp','w+'); foreach($withoutColumn as $row) fputcsv($stream,$row,';','"',''); rewind($stream);
	(new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId(500)->importCsv($stream,';'); fclose($stream);
	$check($option('LTA')['technicalref'] === 'winter' && $option('WVT')['technicalref'] === 'service','Import without the technical reference column dropped the features');
	$optionDb = (new Items_Model_DbTable_Itemopt())->setClientId(500);
	$check($optionDb->updateOptionData((int)$option('RP')['id'],['technicalref' => 'service ; piping']) === ['technicalref' => 'service; piping'] && $optionDb->updateOptionData((int)$option('RP')['id'],['technicalref' => '']) === ['technicalref' => null],'Editor did not normalize features');
	try { $optionDb->updateOptionData((int)$option('RP')['id'],['technicalref' => 'service; service']); $check(false,'Editor saved a repeated feature'); }
	catch(Items_Service_ImportValueError $e) { $check($e->field === 'technicalref' && $e->reason === 'option_reference','Editor feature error: '.$e->reason); }

	// Questions are optional fields of a step after the equipment; each feature once, no dependency on them.
	$config = json_decode($stored,true);
	$config['4'] = array_merge(array_slice($config['4'],0,6),[
		['name' => 'winter_temp','type' => 'number','label' => 'Tiefste Außentemperatur im Winter','unit' => '°C','section' => 'Angaben zur Ausstattung','attribs' => ['step' => 'any']],
		['name' => 'frostschutz','type' => 'select','label' => 'Frostschutz im Stillstand','section' => 'Angaben zur Ausstattung','options' => ['' => 'Bitte wählen','glykol' => 'Glykol im Kreislauf','entleeren' => 'Entleerung','unklar' => 'Noch offen']],
		['name' => 'leitung','type' => 'text','label' => 'Leitungslänge und Anschlusspunkte','section' => 'Angaben zur Ausstattung'],
		['name' => 'einsatzort','type' => 'textarea','label' => 'Einsatzort (Adresse der Anlage)','section' => 'Angaben zur Ausstattung'],
		['name' => 'termin','type' => 'text','label' => 'Gewünschter Termin oder Umfang','section' => 'Angaben zur Ausstattung'],
		['name' => 'zweiter_kreis','type' => 'textarea','label' => 'Zweiter Kreis: Medium, Ein-/Austritt, Durchfluss','section' => 'Angaben zur Ausstattung'],
	],array_slice($config['4'],6));
	$questions = [['feature' => 'winter','fields' => ['winter_temp','frostschutz']],['feature' => 'piping','fields' => ['leitung']],['feature' => 'service','fields' => ['einsatzort','termin']],['feature' => 'water_cooled','fields' => ['zweiter_kreis']]];
	$config['_settings']['selection']['equipment']['questions'] = $questions;
	$normalized = Shops_Model_FormConfig::normalize($config);
	$check(Shops_Model_FormConfig::bergcoldSettings($normalized,$config['_settings']['selection'])['equipment']['questions'] === $questions,'Valid questions rejected or changed');
	$invalid = [[['feature' => 'frost','fields' => ['winter_temp']]],[['feature' => 'winter','fields' => ['winter_temp']],['feature' => 'winter','fields' => ['frostschutz']]],[['feature' => 'winter','fields' => ['pumpe']]],
		[['feature' => 'winter','fields' => ['email']]],[['feature' => 'winter','fields' => ['ausstattung']]],[['feature' => 'winter','fields' => []]],[['feature' => 'winter','fields' => ['winter_temp','winter_temp']]],
		[['feature' => 'winter','fields' => ['unbekannt']]],[['feature' => 'winter','fields' => ['winter_temp'],'sql' => '1']],['feature' => 'winter'],'winter'];
	foreach($invalid as $value) {
		$bad = $config; $bad['_settings']['selection']['equipment']['questions'] = $value;
		try { Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize($bad),$bad['_settings']['selection']); $check(false,'Invalid questions accepted: '.json_encode($value)); }
		catch(InvalidArgumentException $e) { $check(in_array($e->getMessage(),['Invalid equipment question','Unknown equipment setting'],true),'Invalid questions message: '.$e->getMessage()); }
	}
	$dependent = $config; $dependent['4'][] = ['name' => 'frost_detail','type' => 'text','label' => 'Detail','depends_on' => 'frostschutz','depends_value' => 'unklar'];
	try { Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize($dependent),$dependent['_settings']['selection']); $check(false,'Field depending on a question accepted'); }
	catch(InvalidArgumentException $e) { $check($e->getMessage() === 'Invalid equipment question','Dependent question message: '.$e->getMessage()); }
	// The form administration explains a broken question setting and lets a valid one change (it is presentation, not binding).
	$forms = new Admin_Service_InquiryForms();
	$broken = $config; $broken['_settings']['selection']['equipment']['questions'] = [['feature' => 'winter','fields' => ['email']]];
	try { $forms->check(json_encode($broken,JSON_UNESCAPED_UNICODE),$stored); $check(false,'Administration accepted broken questions'); }
	catch(Admin_Service_InquiryFormsException $e) { $check(in_array('ERROR_EQUIPMENT_QUESTION',array_column($e->errors,0),true),'Administration question error: '.json_encode($e->errors)); }
	$check($forms->check(json_encode($config,JSON_UNESCAPED_UNICODE),$stored) !== '','Administration rejected valid questions');
	$db->update('shopinquiryform',['fields' => json_encode($config,JSON_UNESCAPED_UNICODE)],['id = ?' => $form]);
	$settings = $equipmentSettings();
	$definitions = array_column(array_merge(...array_values($normalized)),null,'name');

	// One check per feature: PREM brings winter through LTA, the individual choice without LTA none, LTA alone one, MAG none;
	// the service in MAG and the chosen maintenance contract are one service check naming both.
	$candidate = array_column(array_map(fn($c) => [$c['machine']['sku'],$c],$public($medium(null))['candidates']),1,0)[$m];
	$check(($candidate['refrigerant'] ?? null) === 'R454B','Base refrigerant not shown with the model: '.json_encode($candidate['refrigerant'] ?? null));
	$plain = $offerOf($candidate,'water'); $byCode = array_merge(...array_map(fn($g) => array_column($g['options'],null,'code'),$plain['groups']));
	$value = fn(array $codes) => $plain['digest'].':'.implode(',',array_map(fn($code) => 'o:'.$byCode[$code]['key'],$codes));
	$checksOf = fn(array $codes) => Shops_Service_SelectionEquipment::checks($offerOf($candidate,'water',$value($codes)));
	$kinds = fn(array $checks) => array_column($checks,'feature');
	$check($byCode['LTA']['features'] === [['kind' => 'winter','variant' => null]] && $byCode['P3']['features'] === [] && $byCode['P3']['technical'] === ['kind' => 'hydraulic_pump','variant' => null] && $byCode['PREM']['technical'] === ['kind' => 'hydraulic_pump','variant' => 'IP3'] && $byCode['PREM']['features'] === [],'Offer features: '.json_encode($byCode['LTA']['features']));
	$prem = $checksOf(['PREM']); $single = $checksOf(['P3','AF1P']); $lta = $checksOf(['P3','LTA']); $mag = $checksOf(['MAG']);
	$check($kinds($prem) === ['winter'] && $prem[0]['options'] === ['Winterregelung LTA'] && $kinds($single) === [] && $kinds($lta) === ['winter'] && $kinds($mag) === ['service'],'Winter checks along PREM, individual, LTA, MAG: '.json_encode([$prem,$single,$lta,$mag]));
	// The same with another code and title: winter on the cap valve, which PREM and MAG both contain.
	$db->update('itemopt',['technicalref' => null],['id = ?' => $option('LTA')['id']]); $db->update('itemopt',['technicalref' => 'winter'],['id = ?' => $option('KCF')['id']]);
	$moved = $offerOf($candidate,'water'); $movedCode = array_merge(...array_map(fn($g) => array_column($g['options'],null,'code'),$moved['groups']));
	$movedChecks = fn(array $codes) => $kinds(Shops_Service_SelectionEquipment::checks($offerOf($candidate,'water',$moved['digest'].':'.implode(',',array_map(fn($code) => 'o:'.$movedCode[$code]['key'],$codes)))));
	$check($movedChecks(['PREM']) === ['winter'] && $movedChecks(['P3','AF1P']) === [] && $movedChecks(['MAG']) === ['winter','service'],'Winter on another code and title: '.json_encode([$movedChecks(['PREM']),$movedChecks(['MAG'])]));
	$db->update('itemopt',['technicalref' => null],['id = ?' => $option('KCF')['id']]); $db->update('itemopt',['technicalref' => 'winter'],['id = ?' => $option('LTA')['id']]);
	$service = $checksOf(['MAG','WVT']);
	$check($kinds($service) === ['service'] && count($service[0]['options']) === 2 && !array_diff(['Inbetriebnahme vor Ort','Wartungsvertrag'],$service[0]['options']),'Service element in the package and a chosen service not one check: '.json_encode($service));
	$many = $checksOf(['PREM','WVT','PIPE','R513','WCC']);
	$check($kinds($many) === ['winter','service','piping','refrigerant','water_cooled'] && $many[3]['variant'] === 'R513A','Many combinations: '.json_encode($kinds($many)));
	// Asked fields follow the checks; a field of an inactive feature is not asked.
	$asked = Shops_Service_SelectionEquipment::questionFields($settings,$prem);
	$check($asked === ['winter_temp' => true,'frostschutz' => true,'leitung' => false,'einsatzort' => false,'termin' => false,'zweiter_kreis' => false] && !array_filter(Shops_Service_SelectionEquipment::questionFields($settings,$single)),'Asked fields: '.json_encode($asked));
	// A maintained feature is part of the offer digest: a changed mapping returns an open form to review; options without
	// features keep their digest (the list 05 inquiries above are unchanged).
	$db->update('itemopt',['technicalref' => null],['id = ?' => $option('LTA')['id']]);
	$check(!$offerOf($candidate,'water',$value(['PREM']))['valid'] && $offerOf($candidate,'water')['digest'] !== $plain['digest'],'Changed feature mapping kept a stale choice valid');
	$check($kinds(Shops_Service_SelectionEquipment::checks($offerOf($candidate,'water',$offerOf($candidate,'water')['digest'].':o:'.$byCode['PREM']['key']))) === [],'Unmapped option invented a question');
	$db->update('itemopt',['technicalref' => 'winter; winter'],['id = ?' => $option('LTA')['id']]);
	$broken = $offerOf($candidate,'water');
	$check(in_array('equipment_rule_invalid',$broken['reasons'],true) && array_merge(...array_map(fn($g) => array_column($g['options'],null,'code'),$broken['groups']))['LTA']['features'] === [],'Invalid stored mapping not ignored: '.json_encode($broken['reasons']));
	$db->update('itemopt',['technicalref' => 'winter'],['id = ?' => $option('LTA')['id']]);

	// Sent like the shop: answers of active questions, a version with refrigerant R513A, prices shown.
	$sent = 0;
	$send = function(array $codes, array $extra, string $kind = 'water') use ($db,$scope,$adminSite,$adapter,$loadForm,$form,$public,$medium,$mixtures,$answers,$offerOf,$customer,$settings,$definitions,$m,&$sent): int {
		$candidate = array_column(array_map(fn($c) => [$c['machine']['sku'],$c],$public($medium($mixtures[$kind]))['candidates']),1,0)[$m];
		$offer = $offerOf($candidate,$kind); $byCode = array_merge(...array_map(fn($g) => array_column($g['options'],null,'code'),$offer['groups']));
		$value = $offer['digest'].':'.implode(',',array_map(fn($code) => 'o:'.$byCode[$code]['key'],$codes));
		$posted = ['einsatzbereich' => '0','kuehlleistung' => '20','vorlauf_temp' => '10','umgebung_temp_max' => '35','pumpe' => '0','geraeuschreduktion' => '0','bergcold_choice' => $candidate['choice'],'ausstattung' => $value,
			'firma' => 'Synthetic Questions GmbH','ansprechpartner' => 'Synthetic Person','email' => 'questions-'.(++$sent).'@example.test','plz' => '12345','stadt' => 'Teststadt','privacy' => '1'] + $answers[$kind] + $extra;
		$verify = function(array $selected) use ($offerOf,$kind,$value,$settings,$definitions,$posted) {
			$current = $offerOf($selected,$kind,$value);
			if(!$current['valid']) throw new DomainException('Selection equipment changed',Shops_Service_SelectionEquipment::CHANGED);
			return Shops_Service_SelectionEquipment::evidence($current,Shops_Service_SelectionEquipment::answered(Shops_Service_SelectionEquipment::checks($current),$settings,$definitions,$posted));
		};
		$scope(500,$adminSite); $_SERVER['REMOTE_ADDR'] = '198.51.100.'.($sent % 200 + 30); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []);
		$saved = $adapter->submit($loadForm($form),$posted,$posted + ['_fields' => Shops_Service_InquirySummary::definitions(json_decode($loadForm($form)['fields'],true),$posted)],bin2hex(random_bytes(16)),$verify);
		technicalContext(50,500); $db->update('shopinquirydata',['contactid' => $customer],['id = ?' => $saved['id']]);
		return (int)$saved['id'];
	};
	$variant = $send(['PREM','WVT','R513'],['winter_temp' => '-15','einsatzort' => 'Werk 2, Halle 4','termin' => '']);
	$plainInquiry = $send(['P3'],[]);
	$data = fn(int $id) => json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]),true);
	$record = $data($variant)['_selection']['bergcold_public']['equipment'];
	$check(array_column($record['checks'],'feature') === ['winter','service','refrigerant'] && $record['checks'][0]['answered'] === ['winter_temp'] && $record['checks'][0]['open'] === ['Frostschutz im Stillstand']
		&& $record['checks'][1]['answered'] === ['einsatzort'] && $record['checks'][1]['open'] === ['Gewünschter Termin oder Umfang'] && $record['checks'][2] == ['feature' => 'refrigerant','variant' => 'R513A','options' => ['Kältemittel R513A'],'answered' => [],'open' => []]
		&& !array_diff(['equipment_version_review','equipment_details_open'],$record['reviews']) && array_column($record['selected'],'features','code')['R513'] === [['kind' => 'refrigerant','variant' => 'R513A']],'Documented checks: '.json_encode($record['checks'],JSON_UNESCAPED_UNICODE));
	$check(!isset($data($plainInquiry)['_selection']['bergcold_public']['equipment']['checks']) && !in_array('equipment_version_review',$data($plainInquiry)['_selection']['bergcold_public']['equipment']['reviews'],true),'Choice without features documented checks');

	// Summary: answers with the equipment, open questions, the version hint with the base unit's values; sales hints internal only.
	$row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$variant]);
	$translators = [];
	foreach(['de_DE','en_US'] as $locale) { $translators[$locale] = new DEEC_Translate($locale); $translators[$locale]->loadModule('shops'); }
	$summary = fn(bool $internal, string $locale = 'de_DE') => array_column((new Shops_Service_InquirySummary($locale,fn($key,$args = []) => $translators[$locale]->t($key,$args)))->build($config,$data($variant),$row,$internal)['sections'],null,'key');
	$customerView = $summary(false); $internal = $summary(true); $english = $summary(false,'en_US');
	$rows = array_column($customerView['checks']['rows'],'value','label');
	$check($rows['Hinweis zur Ausführung'] === 'Die 22,00 kW und die Leistungsreserve gelten für das Grundgerät mit R454B. Die Leistung der gewünschten Variante mit R513A prüfen wir für Ihren Betriebspunkt.'
		&& $rows['Winterbetrieb'] === 'Winterregelung LTA · noch offen: Frostschutz im Stillstand' && $rows['Tiefste Außentemperatur im Winter'] === '-15 °C' && $rows['Einsatzort (Adresse der Anlage)'] === 'Werk 2, Halle 4'
		&& $rows['Variante mit Kältemittel R513A'] === 'Kältemittel R513A' && !in_array('Tiefste Außentemperatur im Winter',array_column($customerView['requirements']['rows'],'label'),true),'Public summary of the checks: '.json_encode($customerView['checks']['rows'],JSON_UNESCAPED_UNICODE));
	$check(str_contains(json_encode($internal['checks']['rows'],JSON_UNESCAPED_UNICODE),'maximale Auslegungs-Umgebungstemperatur bleibt unverändert') && !str_contains(json_encode($customerView,JSON_UNESCAPED_UNICODE),'Auslegungs-Umgebungstemperatur bleibt'),'Sales hints not internal only');
	$check(array_column($english['checks']['rows'],'value','label')['Note on the version'] === 'The 22.00 kW and the capacity reserve apply to the base unit with R454B. We check the performance of the requested version with R513A for your operating point.','English version hint');
	$plainRow = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$plainInquiry]);
	$check(!isset(array_column((new Shops_Service_InquirySummary('de_DE'))->build($config,$data($plainInquiry),$plainRow,true)['sections'],null,'key')['checks']),'Summary without features shows checks');
	// Older evidence without checks and a form without questions stay readable as before.
	$old = $data($plainInquiry); $oldConfig = json_decode($stored,true);
	$check(array_column((new Shops_Service_InquirySummary('de_DE'))->build($oldConfig,$old,$plainRow,true)['sections'],'key') === array_column((new Shops_Service_InquirySummary('de_DE'))->build($config,$old,$plainRow,true)['sections'],'key'),'Old form changes the summary');

	// Quote takeover: the version wish is its own position under its title; the printed machine text names the version hint and
	// the customer's answers; sales hints and open questions are internal notes. The PDF without prices shows no internal detail.
	$draft = $take($variant); $machineText = $draft['positions'][$m]['description'];
	$check(isset($draft['positions']['R513']) && $draft['positions']['R513']['title'] === 'Kältemittel R513A' && str_contains($machineText,'gelten für das Grundgerät mit R454B') && str_contains($machineText,'Tiefste Außentemperatur im Winter: -15 °C')
		&& !str_contains($machineText,'noch offen') && !str_contains($machineText,'Auslegungs-Umgebungstemperatur'),'Machine text of the version wish: '.$machineText);
	foreach(['Winterbetrieb: Winterregelung LTA · noch offen: Frostschutz im Stillstand · Winterbetrieb gemeinsam prüfen','Inbetriebnahme und Service vor Ort: Wartungsvertrag · noch offen: Gewünschter Termin oder Umfang','Variante mit Kältemittel R513A: Kältemittel R513A · Leistung und Einsatzgrenzen der Variante prüfen'] as $note)
		$check(str_contains($draft['quote']['notes'],$note),'Quote note missing: '.$note.' / '.$draft['quote']['notes']);
	Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->view = new Zend_View();
	$db->update('quote',['pdfshowprices' => 0,'pdfshowoptions' => 0],['id = ?' => $draft['id']]);
	$pdf = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $draft['id'],'output' => 'file']);
	$text = preg_replace('/\s+/u',' ',shell_exec('pdftotext '.escapeshellarg($pdf['path']).' - 2>/dev/null') ?: '');
	$check(str_contains($text,'Kältemittel R513A') && str_contains($text,'Variante mit R513A prüfen wir') && !preg_match('/noch offen|gemeinsam prüfen|Einsatzgrenzen der Variante|EUR|€/u',$text),'Printed quote of the version wish: '.$text);

	// Back to the list and form of the following checks.
	$db->update('shopinquiryform',['fields' => $stored],['id = ?' => $form]);
	$import($real('09'));
	$check($option('LTA')['technicalref'] === null && !$option('R513') && $loadForm($form)['fields'] === $stored,'Question fixture not restored');
	echo "PASS: option features (several references, import with row and field, kept without column, editor), follow-up question settings, one check per feature also through packages (PREM, individual, LTA, MAG; service in a package plus a chosen one), many combinations, stale and unmapped or invalid mappings, documented answers and open questions, version hint with the base unit's values (DE/EN), sales hints internal, quote takeover and printed text without prices\n";
})();
