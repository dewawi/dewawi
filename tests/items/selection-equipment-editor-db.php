<?php

// Equipment of configured machines in the quote editor (included by selection-configuration-db.php with its real position
// controller): per main position the chosen package with its contents or the individual configuration, separately delivered
// accessories, services and quantities; the shared option rules with their reasons; a deliberate replacement and a switch to
// an individual configuration shown with the dropped positions and the price change, applied atomically under the lock of
// the quote; two identical machines, stale or unauthorized requests and options of other articles. Synthetic acceptance data.
if(PHP_SAPI !== 'cli' || !isset($db, $machine, $import, $header, $mag, $configurationRows, $check, $call, $newQuote, $addMaster, $children, $quotePositions, $validateQuote, $issueTexts, $hasText, $translator, $root)) { http_response_code(404); exit; }

(function() use ($db, $machine, $import, $header, $mag, $configurationRows, $check, $call, $newQuote, $addMaster, $children, $quotePositions, $validateQuote, $issueTexts, $hasText, $translator, $root) {
$m = 'ZZZ-SELECTION-03';
$pump = fn(string $code, string $title, string $price) => [$m,'Hydraulik',$code,$title,$price,'factory','Pumpe','','hydraulic_pump','','',''];
$part = fn(string $set, string $code, string $title, string $price, string $delivery, string $includes = '', string $excludes = '', string $requires = '') => [$m,$set,$code,$title,$price,$delivery,'','','',$includes,$excludes,$requires];
$editorRows = [$pump('P2','Pumpe P2','1200'), $pump('P3','Pumpe P3','1790'), $pump('P5','Pumpe P5','2100'), $pump('IP3','Pumpe IP3','2350'),
	$part('Hydraulik','AF1P','Schmutzfänger AF1P','250','accessory'), $part('Hydraulik','KFA','Füllarmatur KFA','300','accessory'), $part('Hydraulik','KCF','Kappenventil KCF','120','accessory'),
	$part('Hydraulik','LTA','Leitungsanschluss LTA','160','accessory'), $part('Hydraulik','ETV','Entlüftungsventil ETV','90','accessory'), $part('Hydraulik','D3','Druckhalteventil D3','410','accessory'),
	$part('Hydraulik','PHE','Plattenwärmetauscher PHE','1900','factory'), $part('Hydraulik','PHEX','Isolierung Wärmetauscher PHEX','380','factory','','','PHE'),
	$part('Regelung','FRS','Lüfterregelung FRS','1420','factory'), $part('Regelung','FEC','EC-Verflüssigerlüfter','5210','factory','','FRS; LTA'),
	$part('Kältekreis','RCN','Externer Verflüssiger RCN','4800','factory'), $part('Kältekreis','EVX','Elektronisches Expansionsventil EVX','900','factory'), $part('Kältekreis','REFPIPE','Kältemittelleitung','-1','accessory','','','RCN|EVX'),
	$part('Pakete','MAG','Komplettpaket MAG','6630','factory','P3; AF1P; FRS; KFA; KCF','D3'), $part('Pakete','PREM','Premium-Paket','15270','factory','IP3; AF1P; LTA; KFA; KCF; ETV','FRS'),
	$part('Zubehör','RP','Externe Bedientafel','310','accessory'), $part('Zubehör','SD','Schwingungsdämpfer','280','accessory'), $part('Zubehör','PIPE','Hydraulische Verrohrung','-1','accessory'),
	$part('Zubehör','EG20','Ethylenglykol 20 l','135.80','accessory'),
	$part('Service','IBN','Inbetriebnahme','950','service'), $part('Service','MAINT','Wartung im ersten Jahr','1200','service'), $part('Service','WVT','Wartungsvertrag','6390','service','','MAINT'),
	$part('Service','SV12','Servicepaket 12 Monate','1990','service','IBN; MAINT')];
$import(array_merge([$header], $editorRows));
$check(!array_filter(Items_Service_OptionRules::check(array_map(fn($row) => array_combine($header, $row), $editorRows))), 'Synthetic acceptance rules invalid');
technicalContext(50, 500); Zend_Registry::set('DEEC_Translate', $translator);
$ids = $db->fetchPairs('SELECT sku, id FROM itemopt WHERE parentid = ? AND clientid = 500 AND deleted = 0', [$machine]);
$add = fn(int $quote, int $master, string $code, array $post = []) => $call('add', $quote, ['setid' => 0, 'masterid' => $master, 'optionid' => $ids[$code]], $post);
$child = fn(int $master, string $code) => (int)$db->fetchOne('SELECT id FROM quotepos WHERE masterid = ? AND sku = ? AND deleted = 0', [$master, $code]);
$rows = fn(int $quote) => $db->fetchAll('SELECT id, masterid, sku, title, price, quantity, deleted FROM quotepos WHERE parentid = ? ORDER BY id', [$quote]);
// The editor as Sales_PositionController builds it, optionally rendered with the real view script.
$editor = function(int $quote, ?string $locale = null) use ($root) {
	$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
	$request = new Zend_Controller_Request_Http(); $request->setModuleName('sales')->setControllerName('position')->setActionName('index')->setParams(['parent' => 'quote', 'parentid' => $quote, 'type' => 'pos']);
	$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	$controller = new ConfigurationSalesPositionController($request, $response);
	// The application's translate helper shares its class name with the ZF1 helper an earlier test of this process loaded.
	$controller->view->registerHelper(new class { public function translate(string $key, array $args = []): string { return Zend_Registry::get('DEEC_Translate')->t($key, $args); } }, 'translate');
	(new ReflectionMethod($controller, 'buildIndexView'))->invoke($controller);
	if($locale === null) return $controller->view;
	$view = $controller->view; $view->assign(['module' => 'sales', 'controller' => 'quote']);
	$view->addHelperPath($root.'/application/modules/sales/views/helpers', 'Zend_View_Helper'); $view->addScriptPath($root.'/application/views/scripts'); $view->addScriptPath($root.'/application/modules/sales/views/scripts');
	return $view->render('position/index.phtml');
};
$codes = fn(array $options, string $state) => array_values(array_map(fn($o) => $o->sku, array_filter($options, fn($o) => $o->state === $state)));
$option = fn(array $options, string $code) => array_values(array_filter($options, fn($o) => $o->sku === $code))[0];

// Two identical machines: the first with the MAG package and RP, the second with P5; each keeps its own configuration.
$quote = $newQuote(); $first = $addMaster($quote); $second = $addMaster($quote);
foreach([[$first, 'MAG'], [$first, 'RP'], [$second, 'P5']] as [$master, $code]) $check(($result = $add($quote, $master, $code))['ok'] === true, 'Option '.$code.' not added: '.json_encode($result));
$view = $editor($quote); $one = $view->options[$first]; $two = $view->options[$second];
$check($view->equipment[$first] === ['packages' => [['id' => $child($first, 'MAG'), 'name' => 'Komplettpaket MAG (MAG)', 'contents' => ['Pumpe P3', 'Schmutzfänger AF1P', 'Lüfterregelung FRS', 'Füllarmatur KFA', 'Kappenventil KCF'],
	'confirm' => $view->equipment[$first]['packages'][0]['confirm']]], 'groups' => ['accessory' => ['Externe Bedientafel (RP)']], 'mode' => 'package']
	&& $view->equipment[$second] === ['packages' => [], 'groups' => ['factory' => ['Pumpe P5 (P5)']], 'mode' => 'individual'], 'Equipment overview per machine: '.json_encode($view->equipment, JSON_UNESCAPED_UNICODE));
$check(str_contains($view->equipment[$first]['packages'][0]['confirm'], 'Es entfallen: Komplettpaket MAG (MAG): Pumpe P3, Schmutzfänger AF1P, Lüfterregelung FRS, Füllarmatur KFA, Kappenventil KCF')
	&& str_contains($view->equipment[$first]['packages'][0]['confirm'], 'Preisänderung netto: − 6.630,00 €'), 'Switch preview: '.$view->equipment[$first]['packages'][0]['confirm']);
$contained = $codes($one, 'contained'); sort($contained);
$check($contained === ['AF1P','FRS','KCF','KFA','P3'] && $option($one, 'P3')->priceLabel === 'im Paket Komplettpaket MAG (MAG) enthalten' && $codes($two, 'contained') === [], 'Package contents of the right machine: '.json_encode([$codes($one, 'contained'), $codes($two, 'contained')]));
// MAG with P5, D3 or FEC: no competing or double-charged equipment, the reason is named and P5 may deliberately replace the package.
$p5 = $option($one, 'P5'); $d3 = $option($one, 'D3'); $fec = $option($one, 'FEC');
$check($p5->state === 'conflict' && str_contains($p5->reason, 'Pumpe P5 (P5) ersetzt Pumpe P3 (P3) aus dem Paket Komplettpaket MAG (MAG)') && $p5->replace === [$child($first, 'MAG')]
	&& str_contains($p5->replaceConfirm, 'Dafür entfallen: Komplettpaket MAG (MAG) mit Pumpe P3, Schmutzfänger AF1P, Lüfterregelung FRS, Füllarmatur KFA, Kappenventil KCF – 6.630,00 €') && str_contains($p5->replaceConfirm, 'Preisänderung netto: − 4.530,00 €')
	&& $d3->state === 'conflict' && str_contains($d3->reason, 'Druckhalteventil D3 (D3)') && $fec->state === 'conflict' && str_contains($fec->reason, 'Lüfterregelung FRS (FRS)') && !$p5->canAdd && !$d3->canAdd && !$fec->canAdd,
	'MAG with P5, D3 or FEC: '.json_encode([$p5->reason ?? null, $p5->replaceConfirm ?? null, $d3->reason ?? null, $fec->reason ?? null], JSON_UNESCAPED_UNICODE));
$check($option($two, 'P2')->state === 'conflict' && $option($two, 'P2')->replace === [$child($second, 'P5')] && $option($two, 'MAG')->state === 'conflict' && $option($two, 'P3')->state === 'conflict' && $option($two, 'D3')->canAdd, 'Second machine judged by the first one');
foreach(['P5', 'D3', 'FEC'] as $code) $check(($result = $add($quote, $first, $code))['ok'] === false && $result['message'] === 'MESSAGES_POSITION_CONFLICT', 'Direct '.$code.' next to MAG accepted');
$check($children($first) === ['MAG','RP'] && $children($second) === ['P5'], 'Rejected additions changed the draft');
// The second machine stays unchanged when the first one changes: deliberate replacement of MAG by P5, then a switch back.
// The recalculation after each change rewrites every position's total and modification time; the values must stay.
$secondRows = fn() => array_map(fn($row) => array_diff_key($row, ['modified' => 0, 'modifiedby' => 0]), $db->fetchAll('SELECT * FROM quotepos WHERE id = ? OR masterid = ? ORDER BY id', [$second, $second]));
$secondBefore = $secondRows();
$check(($result = $add($quote, $first, 'P5', ['replace' => [$child($first, 'MAG')]]))['ok'] === true && $children($first) === ['RP','P5'], 'Deliberate replacement of the package: '.json_encode($result));
$secondAfter = $secondRows();
$check($secondAfter === $secondBefore, 'Second machine changed with the first: '.json_encode(array_map(fn($a, $b) => array_diff_assoc($a ?? [], $b ?? []), $secondAfter, $secondBefore)));

// Stale, unauthorized and foreign requests change nothing.
$before = $rows($quote);
$check(($result = $add($quote, $first, 'P3', ['replace' => [$child($second, 'P5')]]))['ok'] === false && $result['detail'] === $translator->t('POSITIONS_CONFIGURATION_CHANGED') && $rows($quote) === $before, 'Replacement of positions not shown before: '.json_encode($result));
$check(($result = $add($quote, $first, 'RP', ['replace' => [$child($first, 'P5')]]))['ok'] === false && $rows($quote) === $before, 'Replacement posted for an option that fits');
$rights = $db->fetchOne('SELECT sales FROM permission WHERE userid = 50 AND clientid = 500');
$db->update('permission', ['sales' => json_encode(['quote' => ['view', 'edit', 'add']])], ['userid = ?' => 50, 'clientid = ?' => 500]); technicalContext(50, 500); Zend_Registry::set('DEEC_Translate', $translator);
$check(($result = $add($quote, $first, 'P3', ['replace' => [$child($first, 'P5')]]))['ok'] === false && $rows($quote) === $before, 'Replacement without delete permission');
$db->update('permission', ['sales' => $rights], ['userid = ?' => 50, 'clientid = ?' => 500]); technicalContext(50, 500); Zend_Registry::set('DEEC_Translate', $translator);
$db->insert('item', ['catid' => 0, 'shopid' => 0, 'clientid' => 500, 'sku' => 'ZZZ-SELECTION-06', 'title' => 'Other machine', 'price' => '5000.0000']); $otherItem = (int)$db->lastInsertId();
$db->insert('itemoptset', ['parentid' => $otherItem, 'title' => 'Zubehör', 'ordering' => 1, 'clientid' => 500]); $otherSet = (int)$db->lastInsertId();
$db->insert('itemopt', ['parentid' => $otherItem, 'itemid' => $otherItem, 'optsetid' => $otherSet, 'sku' => 'XO', 'title' => 'Fremde Option', 'price' => '99.0000', 'clientid' => 500, 'ordering' => 1]); $otherOption = (int)$db->lastInsertId();
$check($call('add', $quote, ['setid' => 0, 'masterid' => $first, 'optionid' => $otherOption])['ok'] === false && $call('add', $quote, ['setid' => 0, 'optionid' => $ids['RP']])['ok'] === false && $rows($quote) === $before, 'Option of another article or without main position added');
$db->delete('itemopt', ['id = ?' => $otherOption]); $db->delete('itemoptset', ['id = ?' => $otherSet]); $db->delete('item', ['id = ?' => $otherItem]);
echo "PASS: quote editor per machine: package contents, accessories and reasons at the right one of two identical machines; MAG with P5, D3 or FEC refused with reason; deliberate replacement with preview; stale, unauthorized and foreign requests change nothing\n";

// PREM with IP3, ETV or FRS; with RP and vibration dampers a switch to an individual configuration keeps the accessories and
// adds no former contents; manual positions, prices and free texts are never dropped.
$premQuote = $newQuote(); $prem = $addMaster($premQuote);
foreach(['PREM', 'RP', 'SD'] as $code) $check($add($premQuote, $prem, $code)['ok'] === true, 'Option '.$code.' not added');
$texts = [];
foreach(['IP3', 'ETV', 'FRS'] as $code) { $result = $add($premQuote, $prem, $code); $texts[$code] = $result['detail'] ?? ''; $check($result['ok'] === false, $code.' next to PREM accepted'); }
$check(str_contains($texts['IP3'], 'bereits im Paket Premium-Paket (PREM) enthalten') && str_contains($texts['ETV'], 'bereits im Paket Premium-Paket (PREM) enthalten') && str_contains($texts['FRS'], 'nicht mit Premium-Paket (PREM) kombinierbar'), 'Reasons next to PREM: '.json_encode($texts, JSON_UNESCAPED_UNICODE));
$quotePositions->addPosition(['parentid' => $premQuote, 'masterid' => $prem, 'itemid' => 0, 'possetid' => 0, 'sku' => '', 'title' => 'Hinweis', 'description' => 'Aufstellung bauseits', 'price' => 0, 'taxrate' => 19, 'quantity' => 1, 'total' => 0, 'currency' => 'EUR', 'uom' => '']);
$check($call('edit', $premQuote, ['id' => $child($prem, 'RP')], ['price' => '290,00'])['ok'] === true, 'Manual price of RP not saved');
$view = $editor($premQuote);
$check($view->equipment[$prem]['mode'] === 'package' && $view->equipment[$prem]['groups'] === ['accessory' => ['Externe Bedientafel (RP)', 'Schwingungsdämpfer (SD)']] && str_contains($view->equipment[$prem]['packages'][0]['confirm'], 'Preisänderung netto: − 15.270,00 €'), 'PREM overview: '.json_encode($view->equipment[$prem], JSON_UNESCAPED_UNICODE));
$check($call('delete', $premQuote, [], ['delete' => 'Yes', 'id' => [$view->equipment[$prem]['packages'][0]['id']]])['ok'] === true && $children($prem) === ['RP', 'SD', ''] && (float)$db->fetchOne('SELECT price FROM quotepos WHERE id = ?', [$child($prem, 'RP')]) === 290.0, 'Switch to an individual configuration: '.json_encode($children($prem)));
$view = $editor($premQuote);
$check($view->equipment[$prem]['mode'] === 'individual' && !$codes($view->options[$prem], 'contained') && $option($view->options[$prem], 'IP3')->canAdd && $option($view->options[$prem], 'FRS')->canAdd, 'Former contents still blocked after the switch');
echo "PASS: PREM with IP3, ETV or FRS refused with reason; switch to an individual configuration keeps RP, vibration dampers, the manual price and the free text and adds no former contents\n";

// Alternatives P2/P3, exclusions FRS/FEC and FEC/LTA: the second simultaneous choice is refused, a deliberate replacement works.
$altQuote = $newQuote(); $alt = $addMaster($altQuote);
$check($add($altQuote, $alt, 'P2')['ok'] === true && $add($altQuote, $alt, 'P3')['ok'] === false && $add($altQuote, $alt, 'FRS')['ok'] === true && $add($altQuote, $alt, 'FEC')['ok'] === false, 'Second simultaneous choice accepted');
$view = $editor($altQuote);
$check($option($view->options[$alt], 'P3')->replace === [$child($alt, 'P2')] && str_contains($option($view->options[$alt], 'P3')->replaceConfirm, 'Preisänderung netto: + 590,00 €') && $option($view->options[$alt], 'FEC')->replace === [$child($alt, 'FRS')], 'Replacement offers');
$check($add($altQuote, $alt, 'P3', ['replace' => [$child($alt, 'P2')]])['ok'] === true && $add($altQuote, $alt, 'FEC', ['replace' => [$child($alt, 'FRS')]])['ok'] === true && $children($alt) === ['P3', 'FEC'], 'Deliberate replacements: '.json_encode($children($alt)));
$check(str_contains($add($altQuote, $alt, 'LTA')['detail'] ?? '', 'EC-Verflüssigerlüfter (FEC)') && $children($alt) === ['P3', 'FEC'], 'LTA next to FEC accepted');
echo "PASS: P2 with P3, FRS with FEC and FEC with LTA refused at once, deliberate replacements of P2 and FRS applied\n";

// Service package SV12 with IBN and MAINT once; WVT conflicts per the test rules. PHEX requires PHE; REFPIPE needs RCN or EVX.
$serviceQuote = $newQuote(); $service = $addMaster($serviceQuote);
$check($add($serviceQuote, $service, 'SV12')['ok'] === true && $add($serviceQuote, $service, 'IBN')['ok'] === false && str_contains($add($serviceQuote, $service, 'WVT')['detail'] ?? '', 'Wartung im ersten Jahr'), 'Service package');
foreach(['PHEX', 'REFPIPE'] as $code) $check($add($serviceQuote, $service, $code)['ok'] === true, $code.' not added');
$view = $editor($serviceQuote); $notes = $view->configuration[$service] ?? [];
$check($view->equipment[$service]['packages'][0]['contents'] === ['Inbetriebnahme', 'Wartung im ersten Jahr'] && $option($view->options[$service], 'WVT')->replace === [$child($service, 'SV12')]
	&& in_array('Isolierung Wärmetauscher PHEX (PHEX) erfordert Plattenwärmetauscher PHE (PHE). Ergänzen Sie die Ausstattung oder entfernen Sie Isolierung Wärmetauscher PHEX (PHEX).', $notes, true)
	&& $hasText($notes, 'Kältemittelleitung (REFPIPE) erfordert Externer Verflüssiger RCN (RCN) oder Elektronisches Expansionsventil EVX (EVX)') && $hasText($issueTexts($serviceQuote), 'erfordert Plattenwärmetauscher PHE'), 'Service package and missing prerequisites: '.json_encode($notes, JSON_UNESCAPED_UNICODE));
$check($add($serviceQuote, $service, 'EVX')['ok'] === true && !$hasText($editor($serviceQuote)->configuration[$service] ?? [], 'REFPIPE) erfordert') && $hasText($editor($serviceQuote)->configuration[$service] ?? [], 'PHEX) erfordert'), 'One matching alternative did not meet REFPIPE');
$check($add($serviceQuote, $service, 'PHE')['ok'] === true && !$hasText($issueTexts($serviceQuote), 'erfordert'), 'Met prerequisites still reported');
echo "PASS: SV12 contents once with WVT conflict and replacement offer; PHEX without PHE and REFPIPE without RCN or EVX shown and blocking until met, one alternative suffices\n";

// Reference case after list 09 (synthetic): base 12,600, PREM, RP, WVT and PIPE: 34,570 known with only PIPE open; a free price
// decision of 500 gives 35,070 net, survives a reload and finalizes; the notes of the machine name only the open price.
$refQuote = $newQuote(); $ref = $addMaster($refQuote); $db->update('quotepos', ['price' => 12600, 'total' => 12600], ['id = ?' => $ref]);
foreach(['PREM', 'RP', 'WVT', 'PIPE'] as $code) $check($add($refQuote, $ref, $code)['ok'] === true, $code.' not added to the reference');
Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($refQuote, 'sales', 'quote');
$refErrors = array_values(array_filter($validateQuote($refQuote)['errors'], fn($issue) => str_starts_with($issue['message'], 'DOCUMENT_VALIDATION_POSITION')));
$check((float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?', [$refQuote]) === 34570.0 && array_column($refErrors, 'message') === ['DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED'] && ($editor($refQuote)->configuration[$ref] ?? []) === ['Preis für Hydraulische Verrohrung (PIPE) noch offen. Tragen Sie den Verkaufspreis ein.'], 'Reference before clarification: '.json_encode([$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?', [$refQuote]), $refErrors], JSON_UNESCAPED_UNICODE));
$refBefore = $editor($refQuote, 'de_DE');
$check($call('edit', $refQuote, ['id' => $child($ref, 'PIPE')], ['price' => '500,00'])['ok'] === true, 'Free price decision not saved');
$refView = $editor($refQuote);
$check((float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?', [$refQuote]) === 35070.0 && (float)$db->fetchOne('SELECT price FROM quotepos WHERE id = ?', [$child($ref, 'PIPE')]) === 500.0 && !isset($refView->configuration[$ref])
	&& !array_filter($validateQuote($refQuote)['errors'], fn($issue) => str_starts_with($issue['message'], 'DOCUMENT_VALIDATION_POSITION')), 'Reference after clarification: '.json_encode($issueTexts($refQuote), JSON_UNESCAPED_UNICODE));
echo "PASS: reference PREM, RP, WVT and PIPE: 34,570 known with only PIPE open, 35,070 net after a price decision of 500 that survives a reload and finalizes\n";

// Both entry paths offer the same options: a quote taken over from an inquiry and a manual one (internal sizing) list the same
// option data for the machine; the documented container quantity of a glycol delivery is shown at its machine.
$inquiryOptions = fn(int $quoteId, int $masterId) => array_map(fn($o) => [$o->sku, $o->title, $o->state, $o->group], $editor($quoteId)->options[$masterId]);
$takeQuote = $newQuote(); $take = $addMaster($takeQuote);
$db->insert('shopinquirydata', ['formid' => 0, 'shopid' => 0, 'token' => bin2hex(random_bytes(16)), 'data' => json_encode(['_selection' => ['bergcold_public' => ['equipment' => ['machine' => ['itemid' => $machine, 'sku' => $m], 'selected' => [], 'supplier' => [], 'requirements' => []]]]]), 'quoteid' => $takeQuote, 'clientid' => 500]); $takeRow = (int)$db->lastInsertId();
$manualQuote14 = $newQuote(); $manual = $addMaster($manualQuote14);
$check($inquiryOptions($takeQuote, $take) === $inquiryOptions($manualQuote14, $manual), 'Entry paths offer different option data');
$quotePositions->addPosition(['parentid' => $takeQuote, 'masterid' => $take, 'itemid' => $machine, 'possetid' => 0, 'sku' => 'EG20', 'title' => 'Ethylenglykol 20 l', 'description' => 'Gebinde: 3 × 20 l', 'price' => 135.80, 'taxrate' => 19, 'quantity' => 3, 'total' => 407.40, 'currency' => 'EUR', 'uom' => 'Stk.']);
$check($editor($takeQuote)->equipment[$take]['groups'] === ['accessory' => ['3 × Ethylenglykol 20 l (EG20)']] && !isset($editor($manualQuote14)->equipment[$manual]), 'Glycol containers not shown at their machine');
$db->delete('shopinquirydata', ['id = ?' => $takeRow]);
echo "PASS: inquiry takeover and manual quote offer the same option data; glycol containers 3 × 20 l shown at their machine\n";

// Rendered editor (DE/EN) of two identical machines, a package switch, a replacement and the reference before and after the
// price decision, for the keyboard and layout checks in Chromium (tests/ui/sales-equipment.py).
$uiQuote = $newQuote(); $uiFirst = $addMaster($uiQuote); $uiSecond = $addMaster($uiQuote); $uiRef = $addMaster($uiQuote);
$db->update('quotepos', ['price' => 12600, 'total' => 12600], ['parentid = ?' => $uiQuote]);
foreach([[$uiFirst, 'MAG'], [$uiFirst, 'RP'], [$uiSecond, 'P5'], [$uiRef, 'PREM'], [$uiRef, 'RP'], [$uiRef, 'WVT'], [$uiRef, 'PIPE']] as [$master, $code]) $add($uiQuote, $master, $code);
$quotePositions->addPosition(['parentid' => $uiQuote, 'masterid' => $uiSecond, 'itemid' => $machine, 'possetid' => 0, 'sku' => 'EG20', 'title' => 'Ethylenglykol 20 l', 'description' => 'Gebinde: 3 × 20 l', 'price' => 135.80, 'taxrate' => 19, 'quantity' => 3, 'total' => 407.40, 'currency' => 'EUR', 'uom' => 'Stk.']);
$folder = $GLOBALS['work'].'/sales-equipment'; if(!is_dir($folder)) mkdir($folder);
$page = fn(string $content, string $locale) => '<!doctype html><html lang="'.substr($locale, 0, 2).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="file://'.$root.'/css/ui.css"><body class="edit"><div id="messages"></div><div id="content"><div class="dw-positions" data-parent="quote" data-type="pos">'.$content.'</div></div>'
	.'<script src="file://'.$root.'/library/jQuery/jquery-4.1.0.min.js"></script><script>var language="'.substr($locale, 0, 2).'", module="sales", controller="quote", action="edit", id='.$uiQuote.', baseUrl="/fixture", cookiePath="/fixture", fixtureErrors=[], fixtureCalls=[], fixtureConfirms=[], confirmAnswer=true; window.addEventListener("error", function(e){fixtureErrors.push(e.message);}); window.confirm=function(text){fixtureConfirms.push(text); return confirmAnswer;}; $.fn.datepicker=function(){return this;}; function autosize(){}; $.ajax=function(o){fixtureCalls.push({url:o.url, data:o.data}); if(o.url.indexOf("/index/")<0){if(o.success)o.success({ok:true}); if(o.complete)o.complete();} return $.Deferred().resolve().promise();};</script><script src="file://'.$root.'/js/global.js"></script></body></html>';
foreach(['de_DE', 'en_US'] as $locale) {
	$uiTranslator = new DEEC_Translate($locale); $uiTranslator->loadModule('sales'); Zend_Registry::set('DEEC_Translate', $uiTranslator);
	Zend_Registry::set('Zend_Locale', new Zend_Locale($locale)); Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', $locale));
	$db->update('quotepos', ['price' => 0, 'total' => 0], ['masterid = ?' => $uiRef, 'sku = ?' => 'PIPE']);
	file_put_contents($folder.'/'.$locale.'-before.html', $page($editor($uiQuote, $locale), $locale));
	$db->update('quotepos', ['price' => 500, 'total' => 500], ['masterid = ?' => $uiRef, 'sku = ?' => 'PIPE']);
	file_put_contents($folder.'/'.$locale.'-after.html', $page($editor($uiQuote, $locale), $locale));
}
file_put_contents($folder.'/positions.json', json_encode(['first' => $uiFirst, 'second' => $uiSecond, 'reference' => $uiRef, 'mag' => $child($uiFirst, 'MAG'), 'p5' => $child($uiSecond, 'P5'), 'option_p5' => $ids['P5'], 'option_p2' => $ids['P2']]));
Zend_Registry::set('DEEC_Translate', $translator); Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE')); Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'de_DE'));
$check(str_contains($refBefore, 'data-equipment-switch') && str_contains($refBefore, 'Hydraulische Verrohrung (PIPE) noch offen') && !str_contains($refBefore, '&lt;'), 'Rendered reference editor');

foreach([$quote, $premQuote, $altQuote, $serviceQuote, $refQuote, $takeQuote, $manualQuote14, $uiQuote] as $quoteId) { $db->delete('quotepos', ['parentid = ?' => $quoteId]); $db->delete('quote', ['id = ?' => $quoteId]); }
$import(array_merge([$header], $mag, $configurationRows));
technicalContext(50, 500); Zend_Registry::set('DEEC_Translate', $translator);
})();
