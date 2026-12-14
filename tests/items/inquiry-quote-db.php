<?php

// Public 45-machine inquiry with a selected machine becomes a regular quote draft with revision-bound sizing data.
(function() use ($db,$adminSite,$formId,$mapping,$loadForm,$scope,$adapter,$check,$service,$enabled,$input,$load,$values) {
	technicalContext(50,500); $service->save($adminSite,$enabled,$load()['sha256']);
	$db->insert('contact',['contactid' => 9700,'catid' => 0,'clientid' => 500,'name1' => 'Synthetic sizing customer']); $contact = (int)$db->lastInsertId();
	if(!$db->fetchOne('SELECT id FROM currency WHERE clientid = 500 AND code = ?',['EUR'])) $db->insert('currency',['code' => 'EUR','name' => 'Synthetic Euro','symbol' => 'EUR','clientid' => 500,'ordering' => 0]);
	if(!$db->fetchOne('SELECT id FROM language WHERE clientid = 500')) $db->insert('language',['code' => 'de_DE','name' => 'Synthetic German','clientid' => 500,'ordering' => 0]);
	if(!$db->fetchOne('SELECT id FROM template WHERE clientid = 500')) $db->insert('template',['clientid' => 500,'activated' => 1,'default' => 1]);
	Zend_Controller_Action_HelperBroker::addPath(dirname(__DIR__,2).'/application/controllers/helpers','Application_Controller_Action_Helper');
	Zend_Registry::set('Zend_Locale',new Zend_Locale('de_DE')); Zend_Registry::set('Zend_Currency',new Zend_Currency('EUR','de_DE'));
	$translator = new DEEC_Translate('de_DE'); $translator->loadModule('contacts'); Zend_Registry::set('DEEC_Translate',$translator);
	$m = $mapping($formId); $ip = 0;
	$submit = function(int $rank) use ($db,$adminSite,$formId,$loadForm,$scope,$adapter,$m,$values,$contact,&$ip) {
		$scope(500,$adminSite); $_SERVER['REMOTE_ADDR'] = '203.0.113.'.(++$ip);
		$reference = json_decode($loadForm($formId)['fields'],true)['_settings']['selection'];
		$point = ['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '100'];
		$candidate = $adapter->compare($reference,$point)['candidates'][$rank];
		$posted = array_replace($values,[$m['water_field'] => '7',$m['ambient_field'] => '35',$m['capacity_field'] => '100',$m['item_field'] => $candidate['choice'],'email' => 'sizing-quote@example.test','privacy' => '1']);
		$_SERVER['REMOTE_ADDR'] = '203.0.113.'.(++$ip);
		$saved = $adapter->submit($loadForm($formId),$posted,$posted,bin2hex(random_bytes(16)));
		technicalContext(50,500); $db->update('shopinquirydata',['contactid' => $contact],['id = ?' => $saved['id']]);
		return [(int)$saved['id'],$candidate];
	};
	$workflow = new Contacts_Service_InquiryWorkflow();
	[$id,$candidate] = $submit(0);
	$item = $db->fetchRow('SELECT * FROM item WHERE clientid = 500 AND sku = ? AND deleted = 0',[$candidate['machine']['sku']]);
	$db->update('item',['price' => '12345.5000','specialprice' => null],['id = ?' => $item['id']]);
	$before = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]);
	$created = $workflow->createQuoteDraft($id);
	$quote = $db->fetchRow('SELECT * FROM quote WHERE id = ?',[$created['id']]); $positions = $db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? AND deleted = 0',[$created['id']]);
	$capacity = number_format($candidate['cooling_capacity_kW'],2,',','.').' kW';
	$check($created['created'] && !isset($created['warnings']) && count($positions) === 1 && (int)$positions[0]['itemid'] === (int)$item['id'] && $positions[0]['sku'] === $item['sku'] && (float)$positions[0]['price'] === 12345.5,'Selected machine not taken over as priced quote position');
	foreach(['Auslegungsdaten (vorläufige Berechnung','Kältebedarf: 100 kW','Kälteleistung (Auslegungswert): '.$capacity,'Leistungsreserve','Verdichter-COP'] as $expected) $check(str_contains($positions[0]['description'],$expected),'Quote position misses '.$expected);
	$check(!str_contains($positions[0]['description'],$candidate['choice']) && !str_contains($positions[0]['description'],'payload_sha256'),'Quote position exposes technical identifiers');
	$check(str_starts_with((string)$quote['subject'],'Kaltwassersatz-Anfrage – ') && str_contains((string)$quote['notes'],'Erstellt aus Anfrage #'.$id) && str_contains((string)$quote['notes'],'Auslegungskonfiguration') && (float)$quote['subtotal'] === 12345.5,'Quote header, notes or calculation incomplete');
	$check((int)$db->fetchOne('SELECT quoteid FROM shopinquirydata WHERE id = ?',[$id]) === (int)$created['id'] && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]) === $before,'Inquiry link missing or historical inquiry data changed');
	$quotes = (int)$db->fetchOne('SELECT COUNT(*) FROM quote'); $replay = $workflow->createQuoteDraft($id);
	$check($replay === ['id' => $created['id'],'created' => false] && (int)$db->fetchOne('SELECT COUNT(*) FROM quote') === $quotes,'Repeated quote creation created a duplicate');
	// Item options stay outside quote totals until requested; a requested on-request option needs a price before finalization.
	$errors = fn(int $quoteId) => array_column((new DEEC_Document_FinalizeValidator())->validate($db->fetchRow('SELECT * FROM quote WHERE id = ?',[$quoteId]),'sales','quote')['errors'],'message');
	$check($workflow->optionSummary((int)$item['id']) === ['included' => 0,'priced' => 0,'on_request' => 0,'unavailable' => 0],'Item without options reported an option mapping');
	$db->insert('itemoptset',['parentid' => $item['id'],'title' => 'Synthetic hydraulics','ordering' => 1,'clientid' => 500]); $optionSet = (int)$db->lastInsertId();
	foreach(['SYN-INCLUDED' => null,'SYN-PUMP' => '850.0000','SYN-BUFFER' => '-1.0000','SYN-FAN' => '-2.0000'] as $sku => $price) $db->insert('itemopt',['parentid' => $item['id'],'itemid' => $item['id'],'optsetid' => $optionSet,'sku' => $sku,'title' => 'Synthetic '.$sku,'price' => $price,'clientid' => 500,'ordering' => 1]);
	$check($workflow->optionSummary((int)$item['id']) === ['included' => 1,'priced' => 1,'on_request' => 1,'unavailable' => 1],'Option states were not summarized for the internal view');
	Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($created['id'],'sales','quote');
	$check((float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?',[$created['id']]) === 12345.5 && !in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',$errors($created['id']),true),'Maintained item options changed quote totals or blocked finalization');
	$requested = (new Sales_Model_DbTable_Quotepos())->setClientId(500)->addPosition(['parentid' => $created['id'],'itemid' => $item['id'],'masterid' => $positions[0]['id'],'possetid' => 0,'sku' => 'SYN-BUFFER','title' => 'Synthetic SYN-BUFFER','description' => '','price' => 0,'taxrate' => $positions[0]['taxrate'],'quantity' => 1,'total' => 0,'currency' => 'EUR','uom' => '']);
	$check(in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',$errors($created['id']),true),'Requested on-request option could be finalized without a price');
	$db->update('quotepos',['price' => '640.0000'],['id = ?' => $requested]);
	Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($created['id'],'sales','quote');
	$check((float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?',[$created['id']]) === 12985.5 && !in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',$errors($created['id']),true),'Requested priced option missing from quote totals');
	$db->delete('quotepos',['id = ?' => $requested]); $db->delete('itemopt',['optsetid = ?' => $optionSet]); $db->delete('itemoptset',['id = ?' => $optionSet]);
	Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($created['id'],'sales','quote');
	// Later article changes do not rewrite the draft; its description keeps the stored calculation.
	$db->update('item',['price' => '99999.0000','title' => 'Changed title'],['id = ?' => $item['id']]);
	$check($db->fetchRow('SELECT price, description FROM quotepos WHERE id = ?',[$positions[0]['id']]) === ['price' => $positions[0]['price'],'description' => $positions[0]['description']],'Existing quote position changed with article data');
	// A missing price is flagged for commercial review, never silently accepted as free.
	$db->update('item',['price' => null,'specialprice' => null],['id = ?' => $item['id']]);
	[$unpriced] = $submit(0); $draft = $workflow->createQuoteDraft($unpriced);
	$check(($draft['warnings'] ?? []) === ['price_missing'] && str_contains((string)$db->fetchOne('SELECT notes FROM quote WHERE id = ?',[$draft['id']]),'kein Preis gepflegt'),'Missing price not flagged for review');
	// Finalization of the sizing quote stays blocked until the unpriced machine receives a price.
	$validate = fn() => array_column((new DEEC_Document_FinalizeValidator())->validate($db->fetchRow('SELECT * FROM quote WHERE id = ?',[$draft['id']]),'sales','quote')['errors'],'message');
	$check(in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',$validate(),true),'Unpriced sizing quote could be finalized as free');
	$db->update('quotepos',['price' => '9000.0000','total' => '9000.0000'],['parentid = ?' => $draft['id']]);
	$check(!in_array('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED',$validate(),true),'Priced sizing quote stayed blocked');
	// A changed article identity or manipulated evidence yields no automatic position.
	[$renamed,$renamedCandidate] = $submit(1); $renamedItem = (int)$db->fetchOne('SELECT id FROM item WHERE clientid = 500 AND sku = ?',[$renamedCandidate['machine']['sku']]);
	$db->update('item',['sku' => 'ZZZ-RENAMED'],['id = ?' => $renamedItem]);
	$draft = $workflow->createQuoteDraft($renamed);
	$check(($draft['warnings'] ?? []) === ['item_unavailable'] && !(int)$db->fetchOne('SELECT COUNT(*) FROM quotepos WHERE parentid = ?',[$draft['id']]),'Changed article identity silently replaced');
	$db->update('item',['sku' => $renamedCandidate['machine']['sku']],['id = ?' => $renamedItem]);
	[$forged] = $submit(2); $data = json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$forged]),true);
	$data['_selection']['bergcold_public']['evidence']['cooling_capacity_kW'] = 999.0; $db->update('shopinquirydata',['data' => json_encode($data)],['id = ?' => $forged]);
	$draft = $workflow->createQuoteDraft($forged);
	$check(!(int)$db->fetchOne('SELECT COUNT(*) FROM quotepos WHERE parentid = ?',[$draft['id']]),'Manipulated selection evidence became a quote position');
	// The internal inquiry view shows the stored selection with its calculation basis.
	$detail = (new Contacts_Model_DbTable_Inquiry())->getDetail($id); $view = (new Contacts_Service_InquiryView())->build($detail);
	$text = json_encode($view['selection'],JSON_UNESCAPED_UNICODE);
	$check($view['selection']['machine']['sku'] === $candidate['machine']['sku'] && str_contains($text,$capacity) && str_contains($text,'Berechnungsgrundlage') && !array_filter($view['fields'],fn($field) => $field['name'] === $m['item_field']),'Internal inquiry view lacks the stored selection');
	// Linked notifications are listed per recipient; other inquiries, tenants and campaigns stay out.
	$message = fn(int $client, int $document, string $recipient, string $response, ?int $campaign = null) => $db->insert('emailmessage',['contactid' => 0,'documentid' => $document,'campaignid' => $campaign,'purpose' => 'transaction','module' => 'shops','controller' => 'inquiry','sender' => 'shop@example.test','recipient' => $recipient,'subject' => 'Synthetic','body' => '','clientid' => $client,'messagesent' => '2026-12-12 10:00:00','response' => $response]);
	$message(500,$id,'sizing-quote@example.test','sent'); $message(500,$id,'shop@example.test','550 rejected'); $message(500,$id + 1000,'other@example.test','sent'); $message(501,$id,'foreign@example.test','sent'); $message(500,$id,'campaign@example.test','sent',7);
	$notifications = (new Contacts_Service_InquiryView())->build($detail + ['notifications' => (new Contacts_Model_DbTable_Inquiry())->getNotifications($detail)])['notifications'];
	$check(array_column($notifications,'recipient') === ['sizing-quote@example.test','shop@example.test'] && array_column($notifications,'status') === ['CONTACT_INQUIRIES_MAIL_ACCEPTED','CONTACT_INQUIRIES_MAIL_FAILED'] && $notifications[1]['role'] === 'CONTACT_INQUIRIES_MAIL_INTERNAL','Inquiry notifications are not listed per recipient and tenant');
	// Public site requests use the owner's configured time zone; unknown or missing zones leave it unchanged.
	$zone = date_default_timezone_get(); $config = $db->fetchRow('SELECT id, timezone FROM config WHERE clientid = 500');
	if(!$config) $db->insert('config',['clientid' => 500]);
	$db->update('config',['timezone' => 'America/New_York'],['clientid = ?' => 500]);
	$applied = Application_Model_DbTable_Config::applyTimezone($db,500) && date_default_timezone_get() === 'America/New_York';
	$db->update('config',['timezone' => 'Invalid/Zone'],['clientid = ?' => 500]);
	$check($applied && !Application_Model_DbTable_Config::applyTimezone($db,500) && !Application_Model_DbTable_Config::applyTimezone($db,987654) && date_default_timezone_get() === 'America/New_York','Site time zone not applied from the owner configuration');
	date_default_timezone_set($zone);
	if($config) $db->update('config',['timezone' => $config['timezone']],['id = ?' => $config['id']]); else $db->delete('config',['clientid = ?' => 500]);
	// Later suites search and price the same synthetic articles.
	$db->update('item',['price' => $item['price'],'specialprice' => $item['specialprice'],'title' => $item['title']],['id = ?' => $item['id']]);
	technicalContext(50,500); $service->save($adminSite,$input,$load()['sha256']);
	echo "PASS: quote draft from public selection (article, price, sizing data, notes, inquiry link), replay, unchanged history, missing price, option states, changed article, manipulated evidence and internal view\n";
})();
