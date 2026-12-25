<?php

// Option rules in sales quotes (included by selection-equipment-rules-db.php with its synthetic machine and import): the
// shared rule evaluation, direct position requests through the real position controller (add, edit, copy, delete) in both
// orders, a second identical machine, a foreign tenant's item, an existing faulty draft, incomplete packages, and the
// finalization check for conflicts, requirements, open prices, lost wishes and inquiry choices left to the supplier.
if(PHP_SAPI !== 'cli' || !isset($db, $machine, $import, $header, $mag, $check, $scope, $adminSite)) { http_response_code(404); exit; }

$root = dirname(__DIR__, 2);
$previousTranslator = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
$translator = new DEEC_Translate('de_DE'); $translator->loadModule('sales'); Zend_Registry::set('DEEC_Translate', $translator);
$configurationRows = [
	['ZZZ-SELECTION-03','Hydraulik','P5','Pumpe P5','2100','factory','Pumpenausführung','','hydraulic_pump','','',''],
	['ZZZ-SELECTION-03','Regelung','FEC','EC-Verflüssigerlüfter','5210','factory','','','','','FRS',''],
	['ZZZ-SELECTION-03','Pakete','PREM','Premium-Paket','-1','factory','','','','P3; AF1P; KFA; KCF','',''],
	['ZZZ-SELECTION-03','Zubehör','RP','Externe Bedientafel','310','accessory','','','','','',''],
	['ZZZ-SELECTION-03','Zubehör','EHE','Elektroheizung','500','accessory','','','','','','P2 | P3 | P5'],
	['ZZZ-SELECTION-03','Zubehör','KX','Nicht lieferbar','-2','accessory','','','','','',''],
];
$import(array_merge([$header], $mag, $configurationRows));
technicalContext(50, 500);
$optionRows = array_map(fn($row) => $row->toArray(), iterator_to_array((new Items_Model_DbTable_Itemopt())->setClientId(500)->getPositions($machine)));
$optionIds = array_column($optionRows, 'id', 'sku');

// Shared rule evaluation: alternatives, exclusions, packages with their contents, requirements, unavailable options.
$conflictsOf = fn(array $offered) => array_values(array_map(fn($c) => $c['reason'].':'.$c['code'], Items_Service_OptionRules::configuration($optionRows, $offered)['conflicts']));
foreach([[['P2','P3'], ['alternative:P3']], [['P3','P2'], ['alternative:P2']], [['FRS','FEC'], ['excluded:FEC']], [['FEC','FRS'], ['excluded:FRS']],
	[['MAG','P5'], ['alternative:P5']], [['P5','MAG'], ['alternative:MAG']], [['MAG','P3'], ['contained:P3']], [['P3','MAG'], ['contained:MAG']],
	[['MAG','PREM'], ['contained:PREM']], [['MAG','FEC'], ['excluded:FEC']], [['P2','P2'], ['duplicate:P2']], [['PS','PS'], []], [['KX'], ['unavailable:KX']],
	[['MAG','PS','RP'], []], [['P2','KFB','PS','RP'], []]] as [$offered, $expected]) $check($conflictsOf($offered) === $expected, 'Option rule evaluation '.implode('+', $offered).': '.json_encode($conflictsOf($offered)));
$missingOf = fn(array $offered) => array_map(fn($m) => $m['code'].':'.implode('|', $m['requires']), Items_Service_OptionRules::configuration($optionRows, $offered)['missing']);
$check($missingOf(['EHE']) === ['EHE:P2|P3|P5'] && $missingOf(['EHE','P5']) === [] && $missingOf(['MAG','EHE']) === [] && $missingOf(['RP']) === [], 'Requirement met by a chosen option or package content only');
$check(Items_Service_OptionRules::configuration($optionRows, ['MAG'])['contents'] === array_fill_keys(['P3','AF1P','FRS','KFA','KCF'], 'MAG'), 'Package contents');
$check(Items_Service_OptionRules::priceStatus(null) === 'missing' && Items_Service_OptionRules::priceStatus('') === 'missing' && Items_Service_OptionRules::priceStatus('0') === 'included'
	&& Items_Service_OptionRules::priceStatus('-1') === 'on_request' && Items_Service_OptionRules::priceStatus('-2') === 'unavailable' && Items_Service_OptionRules::priceStatus('-5') === 'invalid', 'Price states');

// A package with an unavailable content is rejected at import with its line; maintained data that became incomplete
// blocks only the package in the public offer.
try { $import(array_merge([$header], $mag, $configurationRows, [['ZZZ-SELECTION-03','Pakete','BAD','Unvollständiges Paket','900','factory','','','','PS; KX','','']])); $check(false, 'Package with unavailable content imported'); }
catch(Items_Service_ImportValidation $e) { $finalErrors = $e->report()['errors']; $check(count($finalErrors) === 1 && $finalErrors[0]['reason'] === 'option_package_unavailable' && $finalErrors[0]['context']['code'] === 'KX' && $finalErrors[0]['record'] > 1, 'Unavailable package content not named with its line: '.json_encode($finalErrors)); }
$check(Items_Service_OptionRules::blockedPackages($optionRows) === [], 'Valid packages blocked');
$db->update('itemopt', ['price' => '-2.0000'], ['id = ?' => $optionIds['KCF']]);
$check(array_keys(Items_Service_OptionRules::blockedPackages((new Items_Model_DbTable_Itemopt())->setClientId(500)->getPositions($machine)->toArray())) === ['MAG','PREM'], 'Package with unavailable content not blocked');
$scope(500, $adminSite);
$publicItem = (new Shops_Model_DbTable_Item())->getItemBySku('ZZZ-SELECTION-03');
$blockedOffer = (new Shops_Service_SelectionEquipment())->offer($publicItem, Shops_Service_SelectionEquipment::base(['base_price' => '9540.0000','offer_price' => null,'currency' => 'EUR']), true, ['field' => 'equipment', 'hints' => [], 'rules' => []], [], [], '');
$offered = array_merge(...array_map(fn($group) => array_column($group['options'], 'code'), $blockedOffer['groups']));
$check(!in_array('MAG', $offered, true) && !in_array('PREM', $offered, true) && in_array('P3', $offered, true) && in_array('equipment_package_incomplete', $blockedOffer['reasons'], true), 'Incomplete package offered or other options lost: '.implode(',', $offered));
$db->update('itemopt', ['price' => '120.0000'], ['id = ?' => $optionIds['KCF']]);

// Real position controller with the CSRF-independent controller logic, parent lock, rights and transactions (the shop
// scope above may have registered another translator).
technicalContext(50, 500); Zend_Registry::set('DEEC_Translate', $translator);
$salesRights = $db->fetchOne('SELECT sales FROM permission WHERE userid = 50 AND clientid = 500');
$db->update('permission', ['sales' => json_encode(['quote' => ['view', 'edit', 'add', 'delete']])], ['userid = ?' => 50, 'clientid = ?' => 500]);
Zend_Controller_Front::getInstance()->setControllerDirectory(['default' => $root.'/application/controllers', 'sales' => $root.'/application/modules/sales/controllers']);
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
if(!Zend_Layout::getMvcInstance()) Zend_Layout::startMvc();
require_once $root.'/application/modules/sales/controllers/PositionController.php';
if(!class_exists('ConfigurationSalesPositionController', false)) eval('class ConfigurationSalesPositionController extends Sales_PositionController { public function init() { $this->_user = Zend_Registry::get("User"); $this->_date = date("Y-m-d H:i:s"); $this->_flashMessenger = $this->_helper->FlashMessenger; $this->view = new Zend_View(); $this->view->addHelperPath("'.$root.'/application/views/helpers", "Zend_View_Helper"); } }');
$call = function(string $action, int $quote, array $params = [], array $post = []) {
	$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $post;
	$request = new Zend_Controller_Request_Http(); $request->setModuleName('sales')->setControllerName('position')->setActionName($action)->setParams($params + ['parent' => 'quote', 'parentid' => $quote, 'type' => 'pos'])->setPost($post);
	$response = new Zend_Controller_Response_Http(); $response->headersSentThrowsException = false; Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new ConfigurationSalesPositionController($request, $response))->{$action.'Action'}();
	return json_decode($response->getBody(), true) ?? ['body' => $response->getBody()];
};
$configTaxrate = (int)$db->fetchOne('SELECT COUNT(*) FROM taxrate WHERE clientid = 500 AND deleted = 0') ? 0 : (int)$db->insert('taxrate', ['clientid' => 500, 'name' => 'Synthetic VAT', 'rate' => 19]);
if($configTaxrate) $configTaxrate = (int)$db->lastInsertId();
$db->insert('contact', ['contactid' => 9731, 'catid' => 0, 'clientid' => 500, 'name1' => 'Synthetic configuration customer']); $configContact = (int)$db->lastInsertId();
$quoteDb = (new Sales_Model_DbTable_Quote())->setClientId(500);
$newQuote = fn() => (int)$quoteDb->create(array_replace((new Sales_Service_CreateDataFactory())->build('quote', $configContact), ['subtotal' => 0, 'taxes' => 0, 'total' => 0]));
$quotePositions = (new Sales_Model_DbTable_Quotepos())->setClientId(500);
$addMaster = fn(int $quote, int $itemId = 0) => (int)$quotePositions->addPosition(['parentid' => $quote, 'itemid' => $itemId ?: $machine, 'possetid' => 0, 'sku' => 'ZZZ-SELECTION-03', 'title' => 'Synthetic rules machine', 'description' => '', 'price' => 10350, 'taxrate' => 19, 'quantity' => 1, 'total' => 10350, 'currency' => 'EUR', 'uom' => 'Stk.']);
$addOption = fn(int $quote, int $master, string $code) => $call('add', $quote, ['setid' => 0, 'masterid' => $master, 'optionid' => $optionIds[$code]]);
$children = fn(int $master) => array_column($db->fetchAll('SELECT sku FROM quotepos WHERE masterid = ? AND deleted = 0 ORDER BY ordering, id', [$master]), 'sku');
$quote = $newQuote(); $firstMaster = $addMaster($quote); $secondMaster = $addMaster($quote);

// Two pumps, fan control with EC fans and a package with an alternative of its content fail in both orders; a second
// identical machine may have another pump.
$check(($result = $addOption($quote, $firstMaster, 'P2'))['ok'] === true && $children($firstMaster) === ['P2'], 'Option not added: '.json_encode($result));
$result = $addOption($quote, $firstMaster, 'P3');
$check($result['ok'] === false && $result['message'] === 'MESSAGES_POSITION_CONFLICT' && str_contains($result['detail'], 'Pumpe P3 (P3) und Pumpe P2 (P2) sind Alternativen') && $children($firstMaster) === ['P2'], 'Second pump added: '.json_encode($result, JSON_UNESCAPED_UNICODE));
$check($addOption($quote, $secondMaster, 'P3')['ok'] === true && $addOption($quote, $secondMaster, 'P2')['ok'] === false && $children($secondMaster) === ['P3'], 'Second identical machine blocked or second pump accepted');
$check($addOption($quote, $firstMaster, 'FRS')['ok'] === true && str_contains(($result = $addOption($quote, $firstMaster, 'FEC'))['detail'] ?? '', 'nicht mit Lüfterregelung FRS (FRS) kombinierbar') && $children($firstMaster) === ['P2','FRS'], 'EC fans with fan control: '.json_encode($result, JSON_UNESCAPED_UNICODE));
$thirdMaster = $addMaster($quote);
$check($addOption($quote, $thirdMaster, 'FEC')['ok'] === true && $addOption($quote, $thirdMaster, 'FRS')['ok'] === false, 'Fan control after EC fans accepted');
$packageMaster = $addMaster($quote);
$check($addOption($quote, $packageMaster, 'MAG')['ok'] === true && str_contains(($result = $addOption($quote, $packageMaster, 'P5'))['detail'] ?? '', 'ersetzt Pumpe P3 (P3) aus dem Paket Standard-Komplettpaket MAG (MAG)')
	&& str_contains($addOption($quote, $packageMaster, 'P3')['detail'] ?? '', 'bereits im Paket Standard-Komplettpaket MAG (MAG) enthalten') && $addOption($quote, $packageMaster, 'FEC')['ok'] === false && $addOption($quote, $packageMaster, 'PREM')['ok'] === false
	&& $addOption($quote, $packageMaster, 'RP')['ok'] === true && $addOption($quote, $packageMaster, 'PS')['ok'] === true && $children($packageMaster) === ['MAG','RP','PS'], 'Package with individual alternative: '.json_encode($result, JSON_UNESCAPED_UNICODE));
$check($addOption($quote, $thirdMaster, 'MAG')['ok'] === false && str_contains($addOption($quote, $secondMaster, 'MAG')['detail'] ?? '', 'Das Paket Standard-Komplettpaket MAG (MAG) enthält Pumpe P3 (P3), das bereits einzeln gewählt ist'), 'Package after an individual alternative or content accepted');

// Copy, edit and delete: a copied option is a duplicate, a copied main position keeps its configuration, a code change
// cannot create a conflict, deleting stays possible.
$p2 = (int)$db->fetchOne('SELECT id FROM quotepos WHERE masterid = ? AND sku = ? AND deleted = 0', [$firstMaster, 'P2']);
$check(str_contains($call('copy', $quote, ['id' => $p2])['detail'] ?? '', 'Pumpe P2 (P2) ist bereits gewählt') && $children($firstMaster) === ['P2','FRS'], 'Copied pump accepted');
$copied = $call('copy', $quote, ['id' => $packageMaster]);
$check($copied['ok'] === true && $children((int)$copied['id']) === ['MAG','RP','PS'], 'Copy of a configured main position rejected: '.json_encode($copied));
$rp = (int)$db->fetchOne('SELECT id FROM quotepos WHERE masterid = ? AND sku = ? AND deleted = 0', [$packageMaster, 'RP']);
$edited = $call('edit', $quote, ['id' => $rp], ['sku' => 'P5']);
$check($edited['ok'] === false && str_contains($edited['errors']['sku'][0] ?? '', 'aus dem Paket') && $db->fetchOne('SELECT sku FROM quotepos WHERE id = ?', [$rp]) === 'RP', 'Code change created a conflict: '.json_encode($edited, JSON_UNESCAPED_UNICODE));
$check($call('edit', $quote, ['id' => $rp], ['title' => 'Bedientafel extern'])['ok'] === true, 'Unrelated edit rejected');

// An existing faulty draft stays correctable step by step: unrelated changes pass, the conflict is shown and blocks finalization.
$faulty = $addMaster($quote);
foreach(['P2' => 1200, 'P3' => 1800] as $code => $price) $quotePositions->addPosition(['parentid' => $quote, 'masterid' => $faulty, 'itemid' => $machine, 'possetid' => 0, 'sku' => $code, 'title' => 'Pumpe '.$code, 'description' => '', 'price' => $price, 'taxrate' => 19, 'quantity' => 1, 'total' => $price, 'currency' => 'EUR', 'uom' => 'Stk.']);
$faultyP3 = (int)$db->fetchOne('SELECT id FROM quotepos WHERE masterid = ? AND sku = ? AND deleted = 0', [$faulty, 'P3']);
$check($call('edit', $quote, ['id' => $faultyP3], ['price' => '1750,00'])['ok'] === true && $addOption($quote, $faulty, 'RP')['ok'] === true, 'Faulty draft not correctable');
$validateQuote = fn(int $quoteId) => (new DEEC_Document_FinalizeValidator())->validate($db->fetchRow('SELECT * FROM quote WHERE id = ?', [$quoteId]), 'sales', 'quote');
$issueTexts = function(int $quoteId, string $kind = 'errors') use ($validateQuote) { $t = Zend_Registry::get('DEEC_Translate'); return array_map(fn($issue) => $t->t($issue['message'], $issue['args']), $validateQuote($quoteId)[$kind]); };
$hasText = fn(array $issueTexts, string $needle) => (bool)array_filter($issueTexts, fn($text) => str_contains($text, $needle));
$check($hasText($issueTexts($quote), 'Pumpe P3 (P3) und Pumpe P2 (P2) sind Alternativen'), 'Faulty configuration did not block finalization: '.json_encode($issueTexts($quote), JSON_UNESCAPED_UNICODE));
$check($call('delete', $quote, [], ['delete' => 'Yes', 'id' => [$faultyP3]])['ok'] === true && !$hasText($issueTexts($quote), 'sind Alternativen'), 'Conflict not resolvable by deleting');

// Foreign tenant: an item of another client with the same code is never evaluated; unchosen options never block.
$db->insert('item', ['catid' => 0, 'shopid' => 0, 'clientid' => 200, 'sku' => 'ZZZ-SELECTION-03', 'title' => 'Foreign machine', 'price' => '1.0000']); $foreignItem = (int)$db->lastInsertId();
$db->insert('itemoptset', ['parentid' => $foreignItem, 'title' => 'Hydraulik', 'ordering' => 1, 'clientid' => 200]); $foreignSet = (int)$db->lastInsertId();
foreach(['P2','P3'] as $code) $db->insert('itemopt', ['parentid' => $foreignItem, 'itemid' => $foreignItem, 'optsetid' => $foreignSet, 'sku' => $code, 'title' => 'Foreign '.$code, 'price' => '-1.0000', 'configgroup' => 'Pumpe', 'clientid' => 200, 'ordering' => 1]);
$foreignMaster = $addMaster($quote, $foreignItem);
foreach(['P2','P3'] as $code) $quotePositions->addPosition(['parentid' => $quote, 'masterid' => $foreignMaster, 'itemid' => $foreignItem, 'possetid' => 0, 'sku' => $code, 'title' => $code, 'description' => '', 'price' => 0, 'taxrate' => 19, 'quantity' => 1, 'total' => 0, 'currency' => 'EUR', 'uom' => '']);
$states = Sales_Service_PositionConfiguration::forCurrentClient()->evaluate($quotePositions->getPositions($quote));
$check(!isset($states[$foreignMaster]) && !isset($states[$thirdMaster]['missing'][0]) && $states[$packageMaster]['conflicts'] === [] && $states[$packageMaster]['open'] === [], 'Foreign item evaluated or unchosen options counted: '.json_encode(array_keys($states)));

// Finalization: an open package price, an unmet requirement and a lost customer wish block it until resolved.
$manualQuote = $newQuote(); $machinePosition = $addMaster($manualQuote);
$check($addOption($manualQuote, $machinePosition, 'PREM')['ok'] === true && $addOption($manualQuote, $machinePosition, 'EHE')['ok'] === true, 'Package on request or heater not added');
$prem = (int)$db->fetchOne('SELECT id FROM quotepos WHERE masterid = ? AND sku = ? AND deleted = 0', [$machinePosition, 'PREM']);
$check((float)$db->fetchOne('SELECT price FROM quotepos WHERE id = ?', [$prem]) === 0.0 && in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED', array_column($validateQuote($manualQuote)['errors'], 'message'), true), 'Open package price did not block a manual quote');
$check(!$hasText($issueTexts($manualQuote), 'Elektroheizung (EHE) erfordert'), 'Requirement met by package content reported as missing');
$call('delete', $manualQuote, [], ['delete' => 'Yes', 'id' => [$prem]]);
$check($hasText($issueTexts($manualQuote), 'Elektroheizung (EHE) erfordert Pumpe P2 (P2) oder Pumpe P3 (P3) oder Pumpe P5 (P5)'), 'Unmet requirement did not block finalization: '.json_encode($issueTexts($manualQuote), JSON_UNESCAPED_UNICODE));
$check($addOption($manualQuote, $machinePosition, 'PREM')['ok'] === true, 'Package not added again');
$prem = (int)$db->fetchOne('SELECT id FROM quotepos WHERE masterid = ? AND sku = ? AND deleted = 0', [$machinePosition, 'PREM']);
$check($call('edit', $manualQuote, ['id' => $prem], ['price' => '6630,00'])['ok'] === true, 'Price decision not saved');
$finalErrors = array_column($validateQuote($manualQuote)['errors'], 'message');
$check(!in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED', $finalErrors, true) && !in_array('DOCUMENT_VALIDATION_POSITION_CONFIGURATION', $finalErrors, true) && (float)$db->fetchOne('SELECT price FROM quotepos WHERE id = ?', [$prem]) === 6630.0, 'Clarified quote still blocked: '.json_encode($issueTexts($manualQuote), JSON_UNESCAPED_UNICODE));
$quotePositions->addPosition(['parentid' => $manualQuote, 'masterid' => $machinePosition, 'itemid' => $machine, 'possetid' => 0, 'sku' => 'GONE', 'title' => 'Entfallene Option', 'description' => '', 'price' => 0, 'taxrate' => 19, 'quantity' => 1, 'total' => 0, 'currency' => 'EUR', 'uom' => '']);
$check($hasText($issueTexts($manualQuote), 'GONE ist keine verfügbare Option dieses Artikels mehr'), 'Lost customer wish did not block finalization');
$db->update('quotepos', ['deleted' => 1], ['parentid = ?' => $manualQuote, 'sku = ?' => 'GONE']);
// A code naming several options of the item is no free position either; with a decided price it stays a regular position.
$zubehoer = (int)$db->fetchOne('SELECT optsetid FROM itemopt WHERE id = ?', [$optionIds['RP']]);
$hydraulik = (int)$db->fetchOne('SELECT optsetid FROM itemopt WHERE id = ?', [$optionIds['P5']]);
$db->insert('itemopt', ['parentid' => $machine, 'itemid' => $machine, 'optsetid' => $hydraulik, 'sku' => 'RP', 'title' => 'Bedientafel (doppelt)', 'price' => '320.0000', 'clientid' => 500, 'ordering' => 99]); $twice = (int)$db->lastInsertId();
$wish = (int)$quotePositions->addPosition(['parentid' => $manualQuote, 'masterid' => $machinePosition, 'itemid' => $machine, 'possetid' => 0, 'sku' => 'RP', 'title' => 'Externe Bedientafel', 'description' => '', 'price' => 0, 'taxrate' => 19, 'quantity' => 1, 'total' => 0, 'currency' => 'EUR', 'uom' => '']);
$check($hasText($issueTexts($manualQuote), 'RP benennt mehrere Optionen dieses Artikels') && $zubehoer !== $hydraulik, 'Ambiguous customer wish did not block finalization: '.json_encode($issueTexts($manualQuote), JSON_UNESCAPED_UNICODE));
$db->update('quotepos', ['price' => '310.0000'], ['id = ?' => $wish]);
$check(!$hasText($issueTexts($manualQuote), 'benennt mehrere Optionen'), 'Priced position with an ambiguous code blocked');
$db->update('quotepos', ['deleted' => 1], ['id = ?' => $wish]); $db->delete('itemopt', ['id = ?' => $twice]);
// An own item without any options keeps an unpriced wish open; the item itself, other items and free texts stay free.
$db->insert('item', ['catid' => 0, 'shopid' => 0, 'clientid' => 500, 'sku' => 'ZZZ-SELECTION-04', 'title' => 'Machine without options', 'price' => '9000.0000']); $bare = (int)$db->lastInsertId();
$bareQuote = $newQuote(); $bareMaster = $addMaster($bareQuote, $bare); $db->update('quotepos', ['sku' => 'ZZZ-SELECTION-04'], ['id = ?' => $bareMaster]);
foreach([[$bare, 'OLD', 'Entfallene Option'], [$bare, 'ZZZ-SELECTION-04', 'Zweitgerät kostenlos'], [$machine, 'ZZZ-SELECTION-03', 'Leihgerät'], [0, '', 'Hinweis']] as [$itemId, $code, $title])
	$quotePositions->addPosition(['parentid' => $bareQuote, 'masterid' => $bareMaster, 'itemid' => $itemId, 'possetid' => 0, 'sku' => $code, 'title' => $title, 'description' => '', 'price' => 0, 'taxrate' => 19, 'quantity' => 1, 'total' => 0, 'currency' => 'EUR', 'uom' => '']);
$bareTexts = array_values(array_filter($issueTexts($bareQuote), fn($text) => str_contains($text, 'Option')));
$check(count($bareTexts) === 1 && str_contains($bareTexts[0], 'OLD ist keine verfügbare Option dieses Artikels mehr'), 'Wish of an item without options: '.json_encode($issueTexts($bareQuote), JSON_UNESCAPED_UNICODE));
$db->update('quotepos', ['deleted' => 1], ['parentid = ?' => $bareQuote, 'sku = ?' => 'OLD']);
$check(!array_filter($issueTexts($bareQuote), fn($text) => str_contains($text, 'Option')), 'Clarified item without options still blocked');
$db->delete('quotepos', ['parentid = ?' => $bareQuote]); $db->delete('quote', ['id = ?' => $bareQuote]); $db->delete('item', ['id = ?' => $bare]);

// The draft shows the open points of each main position and does not offer package contents again.
$check($addOption($quote, $thirdMaster, 'PREM')['ok'] === true, 'Package next to EC fans rejected');
$_SERVER['REQUEST_METHOD'] = 'GET';
$request = new Zend_Controller_Request_Http(); $request->setModuleName('sales')->setControllerName('position')->setActionName('index')->setParams(['parent' => 'quote', 'parentid' => $quote, 'type' => 'pos']);
$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$controller = new ConfigurationSalesPositionController($request, $response);
(new ReflectionMethod($controller, 'buildIndexView'))->invoke($controller);
$draftNotes = $controller->view->configuration; $listedOptions = $controller->view->options[$packageMaster] ?? [];
$containedCodes = array_column(array_filter($listedOptions, fn($o) => $o->state === 'contained'), 'sku'); sort($containedCodes);
$check(($draftNotes[$thirdMaster] ?? []) === ['Preis für Premium-Paket (PREM) noch offen. Tragen Sie den Verkaufspreis ein.'] && !isset($draftNotes[$foreignMaster]) && !isset($draftNotes[$packageMaster]) && $containedCodes === ['AF1P','FRS','KCF','KFA','P3']
	&& !array_filter($listedOptions, fn($o) => $o->state === 'contained' && $o->canAdd), 'Draft notes or package contents in the option list: '.json_encode($draftNotes, JSON_UNESCAPED_UNICODE).' '.json_encode(array_map(fn($o) => [$o->sku, $o->state], $listedOptions)));

// A quote from an inquiry keeps a required choice left to the supplier open until an option of the group is chosen.
$inquiryQuote = $newQuote(); $inquiryMachine = $addMaster($inquiryQuote);
$inquiryEvidence = ['bergcold_public' => ['equipment' => ['machine' => ['itemid' => $machine, 'sku' => 'ZZZ-SELECTION-03'], 'selected' => [], 'supplier' => [['group' => 'Hydraulik'], ['group' => 'Zubehör']],
	'requirements' => [['type' => 'answer', 'label' => 'Pumpe gewünscht', 'value' => 'Ja', 'groups' => ['Hydraulik'], 'status' => 'supplier']]]]];
$db->insert('shopinquirydata', ['formid' => 0, 'shopid' => 0, 'token' => bin2hex(random_bytes(16)), 'data' => json_encode(['_selection' => $inquiryEvidence]), 'quoteid' => $inquiryQuote, 'clientid' => 500]); $inquiryRow = (int)$db->lastInsertId();
$check($hasText($issueTexts($inquiryQuote), 'Auswahl in Hydraulik') && $hasText($issueTexts($inquiryQuote, 'warnings'), 'Auswahl in Zubehör hat der Kunde dem Anbieter überlassen'), 'Supplier choice of a required group did not block finalization');
$check($addOption($inquiryQuote, $inquiryMachine, 'P5')['ok'] === true && !$hasText($issueTexts($inquiryQuote), 'Auswahl in Hydraulik'), 'Chosen pump did not resolve the open choice');
$check(Sales_Service_PositionConfiguration::openInquiryChoices(null, $inquiryEvidence['bergcold_public']['equipment']) === ['required' => [['Hydraulik']], 'supplier' => ['Hydraulik','Zubehör']], 'Open inquiry choices');

// Shop offer of fixed factory packages (synthetic test table): exactly one package, a package is never dissolved by a
// competing single option (the combination is refused in both orders), compatible additions stay, contents meet
// requirements and are not charged again; packages are offered recommended first, otherwise in their maintained order.
$scope(500, $adminSite);
$shopOffer = fn(string $value = '', ?string $medium = null) => (new Shops_Service_SelectionEquipment())->offer($publicItem, Shops_Service_SelectionEquipment::base(['base_price' => '12600.0000', 'offer_price' => null, 'currency' => 'EUR']), true, ['field' => 'equipment', 'hints' => [], 'rules' => []], [], [], $value, [], null, $medium === null ? null : ['mixture' => $medium]);
$plainShop = $shopOffer(); $shopOptions = array_column(array_merge(...array_column($plainShop['groups'], 'options')), null, 'code');
$shopValue = fn(array $codes) => $plainShop['digest'].':'.implode(',', array_map(fn($code) => 'o:'.$shopOptions[$code]['key'], $codes));
$codesOf = fn(array $keys) => array_map(fn($key) => array_values(array_filter($shopOptions, fn($option) => $option['key'] === $key))[0]['code'], $keys);
$check($codesOf($plainShop['packages']) === ['MAG','PREM'] && $shopOptions['MAG']['fixed'] && $shopOptions['PREM']['fixed'] && !$shopOptions['RP']['fixed'] && !array_filter($shopOptions, fn($option) => $option['selected']), 'Factory packages, order or a preselection: '.json_encode($codesOf($plainShop['packages'])));
foreach([['MAG'], ['PREM'], ['PREM','RP'], ['MAG','RP'], ['MAG','EHE'], ['P5','RP'], ['P5','FEC'], ['P2','EHE']] as $codes) $check($shopOffer($shopValue($codes))['valid'], 'Compatible choice refused: '.implode('+', $codes));
foreach([['MAG','PREM'], ['PREM','MAG'], ['PREM','P5'], ['P5','PREM'], ['MAG','P3'], ['MAG','P2'], ['MAG','FEC'], ['FEC','MAG'], ['MAG','KFB'], ['P2','P5']] as $codes) {
	$result = $shopOffer($shopValue($codes));
	$check(!$result['valid'] && count(array_filter(array_merge(...array_column($result['groups'], 'options')), fn($option) => $option['selected'])) === 1, 'Package combined with a competing option or both kept: '.implode('+', $codes));
}
$premium = $shopOffer($shopValue(['PREM','RP'])); $premiumOptions = array_column(array_merge(...array_column($premium['groups'], 'options')), null, 'code');
$check($premium['totals'] === ['known' => '12910.0000', 'complete' => false, 'currency' => 'EUR'] && $premiumOptions['P3']['package'] === $premiumOptions['PREM']['key'] && $premiumOptions['P5']['blocked'] && $premiumOptions['P2']['blocked'] && !$premiumOptions['RP']['blocked'] && !$premiumOptions['MAG']['blocked'],
	'Package with a compatible addition: '.json_encode($premium['totals']));
$check($shopOffer($shopValue(['MAG','EHE']))['requirements'] === [] && $shopOffer($shopValue(['EHE']))['requirements'][0]['requires'] === ['Pumpe P2','Pumpe P3','Pumpe P5'], 'Requirement not met by package contents or not named');
// After a deliberate switch the compatible addition stays and no former content is chosen as a paid single option.
$switched = $shopOffer($shopValue(['RP'])); $switchedOptions = array_column(array_merge(...array_column($switched['groups'], 'options')), null, 'code');
$check($switched['valid'] && $switchedOptions['RP']['selected'] && !array_filter(['P3','AF1P','KFA','KCF'], fn($code) => $switchedOptions[$code]['selected'] || $switchedOptions[$code]['package'] !== null), 'Switch to an individual configuration');
$db->update('itemopt', ['recommended' => 1], ['id = ?' => $optionIds['PREM']]);
$check($codesOf($shopOffer()['packages']) === ['PREM','MAG'], 'Recommended package not offered first');
$db->update('itemopt', ['recommended' => null], ['id = ?' => $optionIds['PREM']]);

// Medium deliveries (synthetic): a registered fluid_supply reference names the contained mixture; it is compared with the
// design medium, never derived from codes or titles; a deviating delivery stays a separate wish and the choice is bound to
// the design medium it was checked against.
$check(Items_Service_OptionRules::reference('fluid_supply:propylene_glycol_water') === ['kind' => 'fluid_supply', 'variant' => 'propylene_glycol_water'], 'Fluid supply reference');
foreach(['fluid_supply', 'fluid_supply:water', 'fluid_supply:brine', 'fluid_supply:EG20'] as $invalid) {
	try { Items_Service_OptionRules::reference($invalid); $check(false, 'Invalid fluid supply accepted: '.$invalid); } catch(InvalidArgumentException $e) {}
}
try { $import(array_merge([$header], $mag, $configurationRows, [['ZZZ-SELECTION-03','Medium','EGX','Glykol unbekannt','300','accessory','','','fluid_supply:brine','','','']])); $check(false, 'Unknown fluid supply imported'); }
catch(Items_Service_ImportValidation $e) { $fluidErrors = $e->report()['errors']; $check(count($fluidErrors) === 1 && $fluidErrors[0]['reason'] === 'option_reference' && $fluidErrors[0]['record'] > 1, 'Unknown fluid supply not named with its line: '.json_encode($fluidErrors)); }
$scope(500, $adminSite);
$check($shopOffer('', 'water')['digest'] === $shopOffer('', 'ethylene_glycol_water')['digest'] && $shopOffer('', 'water')['digest'] === $plainShop['digest'], 'Digest changed without medium deliveries');
$fluidRows = [['ZZZ-SELECTION-03','Medium','EG20','Ethylenglykol 20 l','180','accessory','','1','fluid_supply:ethylene_glycol_water','','',''],
	['ZZZ-SELECTION-03','Medium','PG20','Propylenglykol 20 l','210','accessory','','1','fluid_supply:propylene_glycol_water','','',''],
	['ZZZ-SELECTION-03','Medium','GL20','Glykol 20 l','150','accessory','','','','','','']];
$import(array_merge([$header], $mag, $configurationRows, $fluidRows)); $scope(500, $adminSite);
$fluidOffer = fn(?string $medium, array $codes = []) => (function() use ($shopOffer, $medium, $codes) {
	$plain = $shopOffer('', $medium); $byCode = array_column(array_merge(...array_column($plain['groups'], 'options')), null, 'code');
	$offer = $codes ? $shopOffer($plain['digest'].':'.implode(',', array_map(fn($code) => 'o:'.$byCode[$code]['key'], $codes)), $medium) : $plain;
	return [$offer, array_column(array_merge(...array_column($offer['groups'], 'options')), null, 'code')];
})();
[$ethylene, $ethyleneOptions] = $fluidOffer('ethylene_glycol_water');
// Without maintained supply data the glycol type matches but the concentration stays to be checked: no confirmed match and
// no recommendation (also when maintained as recommended).
$check($ethyleneOptions['EG20']['fluid'] === ['variant' => 'ethylene_glycol_water', 'design' => 'ethylene_glycol_water', 'match' => true, 'concentration' => 'unverified'] && !$ethyleneOptions['EG20']['recommended']
	&& $ethyleneOptions['PG20']['fluid']['match'] === false && !$ethyleneOptions['PG20']['recommended'] && !isset($ethyleneOptions['GL20']['fluid']) && $ethyleneOptions['EG20']['technical']['kind'] === 'fluid_supply' && !isset($ethyleneOptions['EG20']['pump']), 'Ethylene glycol design: matching, deviating and unmapped deliveries');
[, $propyleneOptions] = $fluidOffer('propylene_glycol_water'); [, $waterOptions] = $fluidOffer('water'); [, $unknownOptions] = $fluidOffer(null);
$check($propyleneOptions['PG20']['fluid']['match'] && !$propyleneOptions['EG20']['fluid']['match'] && !$waterOptions['EG20']['fluid']['match'] && !$waterOptions['PG20']['fluid']['match'] && !isset($unknownOptions['EG20']['fluid']), 'Propylene glycol, water or unknown design medium');
$check($shopOffer('', 'ethylene_glycol_water')['digest'] !== $shopOffer('', 'propylene_glycol_water')['digest'], 'Choice with a medium delivery not bound to the design medium');
// A choice checked for ethylene glycol is stale after the medium changed: it is shown again for review, never kept silently.
[$chosen] = $fluidOffer('ethylene_glycol_water', ['EG20']);
$check($chosen['valid'] && !$shopOffer($chosen['value'], 'propylene_glycol_water')['valid'], 'Stale medium delivery kept after a medium change');
[$deviating, $deviatingOptions] = $fluidOffer('ethylene_glycol_water', ['PG20']);
$fluidEvidence = Shops_Service_SelectionEquipment::evidence($deviating);
$deviatingEntry = array_values(array_filter($fluidEvidence['selected'], fn($entry) => $entry['code'] === 'PG20'))[0];
$check($deviating['valid'] && $deviatingEntry['fluid'] === ['variant' => 'propylene_glycol_water', 'design' => 'ethylene_glycol_water', 'match' => false], 'Deviating delivery not documented as a separate wish');
$summaryText = implode("\n", array_map(fn($row) => $row['label'].': '.$row['value'], (new ReflectionMethod(Shops_Service_InquirySummary::class, 'equipmentRows'))->invoke(new Shops_Service_InquirySummary('de_DE'), $fluidEvidence, false)));
$check(str_contains($summaryText, 'Propylenglykol 20 l (PG20) – + 210,00 EUR · Zubehör, lose geliefert · enthält Wasser-Propylenglykol, abweichend vom Auslegungsmedium Wasser-Ethylenglykol (gesonderter Wunsch)'), 'Summary of a deviating delivery: '.$summaryText);
$machineRow = fn() => (new Items_Model_DbTable_Item())->setClientId(500)->getById($machine); $noRules = ['field' => '', 'hints' => [], 'rules' => []];
$fluidQuote = $newQuote(); $fluidMaster = $addMaster($fluidQuote); $fluidNotes = $fluidWarnings = $fluidBlocked = [];
(new ReflectionMethod(Contacts_Service_InquiryWorkflow::class, 'addEquipment'))->invokeArgs(new Contacts_Service_InquiryWorkflow(), [$quotePositions, $fluidQuote, $fluidMaster, $machineRow(), $fluidEvidence, $noRules, 19.0, 'EUR', &$fluidNotes, &$fluidWarnings, &$fluidBlocked]);
$fluidPosition = $db->fetchRow('SELECT * FROM quotepos WHERE parentid = ? AND masterid = ? AND sku = ?', [$fluidQuote, $fluidMaster, 'PG20']);
$check($fluidPosition && (float)$fluidPosition['price'] === 210.0 && str_contains($fluidPosition['description'], 'weicht vom Auslegungsmedium Wasser-Ethylenglykol ab') && in_array('equipment_review', $fluidWarnings, true) && str_contains(implode(' ', $fluidNotes), 'Gesonderter Kundenwunsch'), 'Deviating delivery taken over as a matching fill: '.json_encode([$fluidPosition['description'] ?? null, $fluidNotes], JSON_UNESCAPED_UNICODE));
$db->delete('quotepos', ['parentid = ?' => $fluidQuote]); $db->delete('quote', ['id = ?' => $fluidQuote]);
$db->delete('itemopt', ['parentid = ?' => $machine, 'clientid = ?' => 500, 'sku IN (?)' => ['EG20', 'PG20', 'GL20']]); $db->delete('itemoptset', ['parentid = ?' => $machine, 'clientid = ?' => 500, 'title = ?' => 'Medium']);
echo "PASS: medium deliveries: registered fluid_supply references, import rejection with line, matching, deviating and unmapped deliveries for water, ethylene and propylene glycol, unchanged digests without them, stale choice after a medium change, documented separate wish in summary and quote draft\n";
echo "PASS: factory packages in the shop offer: exactly one, not dissolved by competing options in either order, compatible additions, requirements met by contents, deliberate switch without former contents, recommended first\n";

// Reference case modeled on a real inquiry (synthetic data): base 12,600 net, package PREM, service WVT and piping PIPE on request,
// RP priced. Customer view and confirmation, draft structure, finalization before and after clarification, reprint after master
// data changes; counter-check with the package MAG. Maintained amounts are taken over without smoothing or further discounts.
$import(array_merge([$header], $mag, $configurationRows, [['ZZZ-SELECTION-03','Zubehör','WVT','Wartungsvertrag','-1','service','','','','','',''], ['ZZZ-SELECTION-03','Zubehör','PIPE','Hydraulische Verrohrung','-1','accessory','','','','','','']]));
$scope(500, $adminSite);
$caseShop = $shopOffer(); $caseOptions = array_column(array_merge(...array_column($caseShop['groups'], 'options')), null, 'code');
$caseValue = fn(array $codes) => $caseShop['digest'].':'.implode(',', array_map(fn($code) => 'o:'.$caseOptions[$code]['key'], $codes));
$case = $shopOffer($caseValue(['PREM','RP','WVT','PIPE'])); $caseEvidence = Shops_Service_SelectionEquipment::evidence($case);
$confirmation = (new Shops_Service_InquirySummary('de_DE'))->confirmation(['machine' => ['title' => 'Synthetic rules machine', 'sku' => 'ZZZ-SELECTION-03', 'equipment' => $caseEvidence, 'evidence' => []]], ['id' => 4711]);
$openTitles = $confirmation['open']; sort($openTitles);
$check($case['valid'] && $case['totals'] === ['known' => '12910.0000', 'complete' => false, 'currency' => 'EUR'] && $openTitles === ['Hydraulische Verrohrung', 'Premium-Paket', 'Wartungsvertrag']
	&& array_diff_key($confirmation, ['open' => 0]) === ['number' => 4711, 'model' => 'Synthetic rules machine', 'total' => '12.910,00 EUR', 'complete' => false], 'Customer view of the reference case: '.json_encode([$case['totals'], $confirmation], JSON_UNESCAPED_UNICODE));
$caseSummary = implode("\n", array_map(fn($row) => $row['label'].': '.$row['value'], (new ReflectionMethod(Shops_Service_InquirySummary::class, 'equipmentRows'))->invoke(new Shops_Service_InquirySummary('de_DE'), $caseEvidence, false)));
$check(substr_count($caseSummary, 'Premium-Paket (PREM) – Preis auf Anfrage · werkseitig montiert · enthält Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF') === 1 && !str_contains($caseSummary, 'Pumpe P3 (P3)'), 'Package contents not summarized once under the package: '.$caseSummary);
$caseQuote = $newQuote(); $caseMaster = $addMaster($caseQuote); $db->update('quotepos', ['price' => 12600, 'total' => 12600], ['id = ?' => $caseMaster]);
$caseNotes = $caseWarnings = $caseBlocked = [];
(new ReflectionMethod(Contacts_Service_InquiryWorkflow::class, 'addEquipment'))->invokeArgs(new Contacts_Service_InquiryWorkflow(), [$quotePositions, $caseQuote, $caseMaster, $machineRow(), $caseEvidence, $noRules, 19.0, 'EUR', &$caseNotes, &$caseWarnings, &$caseBlocked]);
Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($caseQuote, 'sales', 'quote');
$casePositions = $db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? AND deleted = 0 ORDER BY id', [$caseQuote]); $caseSubs = array_column(array_filter($casePositions, fn($p) => (int)$p['masterid'] === $caseMaster), null, 'sku');
$caseCodes = array_keys($caseSubs); sort($caseCodes);
$check(count($casePositions) === 5 && $caseCodes === ['PIPE', 'PREM', 'RP', 'WVT'] && array_map(fn($p) => (float)$p['price'], $caseSubs) == ['PREM' => 0.0, 'RP' => 310.0, 'WVT' => 0.0, 'PIPE' => 0.0] && (float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?', [$caseQuote]) === 12910.0
	&& array_map(fn($title) => substr_count(implode(' ', array_column($casePositions, 'description')), $title), ['Pumpe P3', 'Schmutzfänger AF1P', 'Füllarmatur KFA', 'Kappenventil KCF']) === [1, 1, 1, 1], 'Reference draft: '.json_encode(array_map(fn($p) => [$p['sku'], $p['masterid'], $p['price']], $casePositions)));
$check(count(array_filter($validateQuote($caseQuote)['errors'], fn($e) => $e['message'] === 'DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED')) >= 1, 'Reference draft with three open prices could be finalized');
foreach(['PREM' => '4100,00', 'WVT' => '780,00', 'PIPE' => '1450,00'] as $code => $amount) $check($call('edit', $caseQuote, ['id' => (int)$caseSubs[$code]['id']], ['price' => $amount])['ok'] === true, 'Price of '.$code.' not clarified');
Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($caseQuote, 'sales', 'quote');
$caseErrors = array_column($validateQuote($caseQuote)['errors'], 'message');
$check(!in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED', $caseErrors, true) && !in_array('DOCUMENT_VALIDATION_POSITION_CONFIGURATION', $caseErrors, true) && (float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?', [$caseQuote]) === 19240.0, 'Clarified reference draft: '.json_encode($caseErrors));
$db->update('quote', ['pdfshowprices' => 1, 'pdfshowoptions' => 1], ['id = ?' => $caseQuote]);
$caseText = fn() => preg_replace('/\s+/u', ' ', shell_exec('pdftotext '.escapeshellarg((new DEEC_Pdf())->generate(['module' => 'sales', 'controller' => 'quote', 'documentId' => $caseQuote, 'output' => 'file'])['path']).' - 2>/dev/null') ?: '');
$printed = $caseText();
$db->update('itemopt', ['price' => '9999.0000', 'title' => 'Geänderter Titel'], ['parentid = ?' => $machine, 'clientid = ?' => 500, 'sku IN (?)' => ['PREM', 'RP', 'P3']]); $db->update('item', ['price' => '99999.0000'], ['id = ?' => $machine]);
$check($printed !== '' && str_contains($printed, '19.240,00') && substr_count($printed, 'Pumpe P3') === 1 && $caseText() === $printed, 'Reprint of the reference quote changed with master data: '.substr($printed, 0, 600));
$db->update('item', ['price' => '10350.0000'], ['id = ?' => $machine]);
$import(array_merge([$header], $mag, $configurationRows, [['ZZZ-SELECTION-03','Zubehör','WVT','Wartungsvertrag','-1','service','','','','','',''], ['ZZZ-SELECTION-03','Zubehör','PIPE','Hydraulische Verrohrung','-1','accessory','','','','','','']]));
// Counter-check: the package price counts as a whole, not as the sum of its contents, and without a second discount.
$db->update('itemopt', ['price' => '6630.0000'], ['parentid = ?' => $machine, 'clientid = ?' => 500, 'sku = ?' => 'MAG']);
$scope(500, $adminSite); $caseShop = $shopOffer(); $caseOptions = array_column(array_merge(...array_column($caseShop['groups'], 'options')), null, 'code');
$caseValue = fn(array $codes) => $caseShop['digest'].':'.implode(',', array_map(fn($code) => 'o:'.$caseOptions[$code]['key'], $codes));
$check($shopOffer($caseValue(['MAG']))['totals'] === ['known' => '19230.0000', 'complete' => true, 'currency' => 'EUR'] && $shopOffer($caseValue(['MAG','RP']))['totals'] === ['known' => '19540.0000', 'complete' => true, 'currency' => 'EUR'], 'Package counter-check totals');
$db->delete('quotepos', ['parentid = ?' => $caseQuote]); $db->delete('quote', ['id = ?' => $caseQuote]);
$db->delete('itemopt', ['parentid = ?' => $machine, 'clientid = ?' => 500, 'sku IN (?)' => ['WVT', 'PIPE']]);
echo "PASS: reference case: 12,910 net known with exactly three open prices, confirmation, package contents once, draft with one main and four direct positions, finalization blocked until clarified, identical reprint after master data changes, package counter-check\n";

require __DIR__.'/selection-equipment-editor-db.php';
require __DIR__.'/selection-equipment-finalize-db.php';
$db->delete('shopinquirydata', ['id = ?' => $inquiryRow]);
foreach([$quote, $manualQuote, $inquiryQuote] as $quoteId) { $db->delete('quotepos', ['parentid = ?' => $quoteId]); $db->delete('quote', ['id = ?' => $quoteId]); }
$db->delete('itemopt', ['parentid = ?' => $foreignItem]); $db->delete('itemoptset', ['id = ?' => $foreignSet]); $db->delete('item', ['id = ?' => $foreignItem]); $db->delete('contact', ['id = ?' => $configContact]);
$db->update('permission', ['sales' => $salesRights], ['userid = ?' => 50, 'clientid = ?' => 500]);
if($configTaxrate) $db->delete('taxrate', ['id = ?' => $configTaxrate]);
$import(array_merge([$header], $mag));
if($previousTranslator !== null) Zend_Registry::set('DEEC_Translate', $previousTranslator);
echo "PASS: configuration rules per main position (alternatives, exclusions, packages, contents, requirements, open prices) on real position add/copy/edit/delete in both orders, second machine, faulty drafts, foreign tenant, finalization with price decision, incomplete packages at import and in the public offer, inquiry choices\n";
