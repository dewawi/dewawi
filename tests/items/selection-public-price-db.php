<?php

// Public prices of a database selection: list and valid special price of the current articles, shown values bound to the choice,
// documented in evidence, summary and email, and the documented price as quote draft basis without further discounts.
(function() use ($db,$adminSite,$formId,$mapping,$loadForm,$scope,$adapter,$check,$reject,$service,$input,$enabled,$load,$values,$ids) {
	// Shared projection; the reference amounts of the price list, the advantage derived from the maintained prices only.
	$price = fn(array $item, bool $active = true) => Shops_Service_InquirySelection::publicPrice($item + ['currency' => 'EUR'], $active);
	$list = fn(string $amount) => ['list_price' => $amount,'special_price' => null,'price' => $amount,'currency' => 'EUR','discount_percent' => null];
	$check($price(['price' => '10600.0000','specialprice' => '9540.0000']) === ['list_price' => '10600.0000','special_price' => '9540.0000','price' => '9540.0000','currency' => 'EUR','discount_percent' => '10'],'Reference special price not projected');
	foreach([['11500.0000','10350.0000'],['11200.0000','10080.0000']] as [$base,$special]) $check($price(['price' => $base,'specialprice' => $special])['discount_percent'] === '10','Reference saving not derived from the prices');
	foreach([null,'','0.0000','-1.0000','10600.0000','12000.0000','abc'] as $special) $check($price(['price' => '10600.0000','specialprice' => $special]) === $list('10600.0000'),'Missing, invalid or excessive special price used: '.var_export($special,true));
	$check($price(['price' => '1000','specialprice' => '900.01'])['discount_percent'] === '9.9' && $price(['price' => '1000','specialprice' => '905'])['discount_percent'] === '9.5' && $price(['price' => '1000','specialprice' => '999.9999'])['discount_percent'] === null && $price(['price' => '1000','specialprice' => '999.9999'])['price'] === '999.9999','Saving overstated');
	foreach([['price' => null],['price' => ''],['price' => '0.0000'],['price' => '-5'],['price' => '1e9'],['price' => '10600','currency' => 'eur'],['price' => '10600','currency' => 'EURO'],['price' => '10600','currency' => '']] as $item) $check($price($item + ['specialprice' => '9540']) === null,'Price without valid base price or currency shown: '.json_encode($item));
	$check($price(['price' => '10600','specialprice' => '9540'],false) === null,'Price in an inactive currency shown');

	technicalContext(50,500); $service->save($adminSite,$enabled,$load()['sha256']);
	if(!$db->fetchOne('SELECT id FROM currency WHERE clientid = 500 AND code = ? AND deleted = 0',['EUR'])) $db->insert('currency',['code' => 'EUR','name' => 'Synthetic Euro','symbol' => 'EUR','clientid' => 500,'ordering' => 0]);
	if(!$db->fetchOne('SELECT id FROM currency WHERE clientid = 200 AND code = ? AND deleted = 0',['CHF'])) $db->insert('currency',['code' => 'CHF','name' => 'Foreign franc','symbol' => 'CHF','clientid' => 200,'ordering' => 0]);
	if(!$db->fetchOne('SELECT id FROM language WHERE clientid = 500')) $db->insert('language',['code' => 'de_DE','name' => 'Synthetic German','clientid' => 500,'ordering' => 0]);
	if(!$db->fetchOne('SELECT id FROM template WHERE clientid = 500')) $db->insert('template',['clientid' => 500,'activated' => 1,'default' => 1]);
	$skus = $db->fetchPairs('SELECT sku, id FROM item WHERE clientid = 500 AND id IN ('.implode(',',array_map('intval',$ids)).')');
	$original = $db->fetchAll('SELECT id, price, specialprice, currency FROM item WHERE id IN ('.implode(',',array_map('intval',$ids)).')');
	$reference = ['ZZZ-SELECTION-00' => ['10600.0000','9540.0000'],'ZZZ-SELECTION-01' => ['11500.0000','10350.0000'],'ZZZ-SELECTION-02' => ['11200.0000','10080.0000']];
	$setPrices = function() use ($db,$skus,$reference) { foreach($reference as $sku => [$base,$special]) $db->update('item',['price' => $base,'specialprice' => $special,'currency' => 'EUR'],['id = ?' => $skus[$sku]]); };
	$setPrices();
	$point = ['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '100'];
	$ip = 0; $next = function() use (&$ip) { $_SERVER['REMOTE_ADDR'] = '198.51.100.'.(++$ip % 250 + 1); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []); };
	$compare = function(string $choice = '') use ($scope,$adminSite,$adapter,$mapping,$formId,$point,$next) { $scope(500,$adminSite); $next(); return $adapter->compare($mapping($formId),$point,$choice); };
	$shown = fn(array $result) => array_column(array_map(fn($c) => [$c['machine']['sku'],array_intersect_key($c,array_flip(['base_price','offer_price','discount_percent','currency']))],$result['candidates']),1,0);
	$submit = function(string $choice, array $extra = []) use ($scope,$adminSite,$adapter,$loadForm,$formId,$mapping,$values,$next) {
		$scope(500,$adminSite); $next(); $m = $mapping($formId);
		$posted = array_replace($values,[$m['water_field'] => '7',$m['ambient_field'] => '35',$m['capacity_field'] => '100',$m['item_field'] => $choice,'email' => 'sizing-price@example.test','privacy' => '1'],$extra);
		return $adapter->submit($loadForm($formId),$posted,$posted,bin2hex(random_bytes(16)));
	};
	$stored = fn(int $id) => json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]),true);

	$result = $compare();
	$check($shown($result) === ['ZZZ-SELECTION-00' => ['base_price' => '10600.0000','offer_price' => '9540.0000','discount_percent' => '10','currency' => 'EUR'],'ZZZ-SELECTION-01' => ['base_price' => '11500.0000','offer_price' => '10350.0000','discount_percent' => '10','currency' => 'EUR'],'ZZZ-SELECTION-02' => ['base_price' => '11200.0000','offer_price' => '10080.0000','discount_percent' => '10','currency' => 'EUR']],'Public list and special prices not shown: '.json_encode($shown($result)));
	$check(!str_contains(json_encode($result),'"cost"') && !str_contains(json_encode($result),'margin'),'Internal purchase prices or margins exposed');
	$choices = array_column(array_map(fn($c) => [$c['machine']['sku'],$c['choice']],$result['candidates']),1,0);

	// Excessive, missing or foreign-currency prices fall back to the list price or "on request".
	$db->update('item',['specialprice' => '12000.0000'],['id = ?' => $skus['ZZZ-SELECTION-00']]); $db->update('item',['price' => null],['id = ?' => $skus['ZZZ-SELECTION-01']]); $db->update('item',['currency' => 'CHF'],['id = ?' => $skus['ZZZ-SELECTION-02']]);
	$fallback = $shown($compare());
	$check($fallback['ZZZ-SELECTION-00'] === ['base_price' => '10600.0000','offer_price' => null,'discount_percent' => null,'currency' => 'EUR'] && $fallback['ZZZ-SELECTION-01'] === ['base_price' => null,'offer_price' => null,'discount_percent' => null,'currency' => null] && $fallback['ZZZ-SELECTION-02'] === $fallback['ZZZ-SELECTION-01'],'Invalid prices or foreign tenant currency shown: '.json_encode($fallback));

	// A changed price after the choice renews the recommendation; the old choice is never stored with prices not shown.
	$setPrices(); $db->update('item',['specialprice' => '9000.0000'],['id = ?' => $skus['ZZZ-SELECTION-00']]);
	$changed = $compare($choices['ZZZ-SELECTION-00']);
	$check($changed['invalid'] && $changed['selected'] === null && $shown($changed)['ZZZ-SELECTION-00']['offer_price'] === '9000.0000' && $shown($changed)['ZZZ-SELECTION-00']['discount_percent'] === '15','Changed special price kept the old choice');
	$count = (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	$reject(fn() => $submit($choices['ZZZ-SELECTION-00']),'Inquiry stored with a price the visitor did not see');
	$check((int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata') === $count,'Rejected price change stored an inquiry');
	$setPrices(); $check($compare($choices['ZZZ-SELECTION-00'])['selected']['machine']['sku'] === 'ZZZ-SELECTION-00','Restored price did not restore the choice');

	// Stored evidence documents the shown price; posted price fields are ignored.
	$saved = $submit($choices['ZZZ-SELECTION-00'],['base_price' => '1','offer_price' => '1','price' => '1','specialprice' => '1','currency' => 'XXX']);
	$data = $stored($saved['id']); $commercial = $data['_selection']['bergcold_public']['evidence']['commercial'];
	$check($commercial === ['status' => 'review_required','base_price' => '10600.0000','currency' => 'EUR','public_price' => ['list_price' => '10600.0000','special_price' => '9540.0000','price' => '9540.0000','currency' => 'EUR','discount_percent' => '10']] && $data['_selection']['eligible'] === false,'Shown price not documented or manipulated: '.json_encode($commercial));
	$row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$saved['id']]); $config = json_decode($loadForm($formId)['fields'],true);
	foreach(['de_DE' => '9.540,00 EUR Sonderpreis (Listenpreis 10.600,00 EUR, Preisvorteil 10 %)','en_US' => '9,540.00 EUR special price (list price 10,600.00 EUR, saving 10 %)'] as $locale => $expected) {
		$translator = new DEEC_Translate($locale); $translator->loadModule('shops');
		$summary = (new Shops_Service_InquirySummary($locale,fn($key,$args = []) => $translator->t($key,$args)))->build($config,$data,$row);
		$selected = array_values(array_filter($summary['sections'],fn($section) => $section['key'] === 'selected'))[0]['rows'];
		$check(in_array($expected,array_column($selected,'value'),true) && str_contains(Shops_Service_InquirySummary::html($summary),htmlspecialchars($expected)),'Summary or email lacks the documented price in '.$locale);
	}

	// Quote draft: the documented special price is the starting point; existing price rules are not combined with it.
	Zend_Controller_Action_HelperBroker::addPath(dirname(__DIR__,2).'/application/controllers/helpers','Application_Controller_Action_Helper');
	Zend_Registry::set('Zend_Locale',new Zend_Locale('de_DE')); Zend_Registry::set('Zend_Currency',new Zend_Currency('EUR','de_DE'));
	$translator = new DEEC_Translate('de_DE'); $translator->loadModule('contacts'); Zend_Registry::set('DEEC_Translate',$translator);
	$db->insert('contact',['contactid' => 9710,'catid' => 0,'clientid' => 500,'name1' => 'Synthetic price customer']); $contact = (int)$db->lastInsertId();
	$db->insert('pricerule',['title' => 'Synthetic general discount','amount' => 5,'action' => 'bypercent','itemcatid' => 0,'clientid' => 500,'activated' => 1]); $rule = (int)$db->lastInsertId();
	$workflow = new Contacts_Service_InquiryWorkflow();
	$draft = function(int $id) use ($db,$contact,$workflow) {
		technicalContext(50,500); $db->update('shopinquirydata',['contactid' => $contact],['id = ?' => $id]);
		$created = $workflow->createQuoteDraft($id);
		return $created + ['quote' => $db->fetchRow('SELECT * FROM quote WHERE id = ?',[$created['id']]),'positions' => $db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? AND deleted = 0',[$created['id']])];
	};
	$before = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']]);
	$quote = $draft($saved['id']); $position = $quote['positions'][0];
	$check(!isset($quote['warnings']) && count($quote['positions']) === 1 && (float)$position['price'] === 9540.0 && $position['currency'] === 'EUR' && (float)$quote['quote']['subtotal'] === 9540.0,'Documented special price not taken over: '.json_encode([$quote['warnings'] ?? null,$position['price'],$quote['quote']['subtotal']]));
	$check(str_contains((string)$quote['quote']['notes'],'9.540,00 EUR Sonderpreis (Listenpreis 10.600,00 EUR, Preisvorteil 10 %)') && str_contains((string)$quote['quote']['notes'],'nicht angewendet') && !str_contains($position['description'],'9.540'),'Public price note missing or price in the technical description');
	$check(!(int)$db->fetchOne('SELECT COUNT(*) FROM pricerulepos WHERE parentid = ? AND deleted = 0',[$position['id']]),'Price rules combined with the special price');
	$check($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']]) === $before,'Quote draft changed the stored inquiry');
	// Individual machine prices reach the draft exactly as maintained: no smoothing, no price steps, no second discount, also
	// for a special price without a round percentage.
	foreach([['8540.0000','7686.0000','10'],['9350.0000','8415.0000','10'],['9350.0000','8333.3300','10.8']] as [$base,$special,$percent]) {
		technicalContext(50,500); $db->update('item',['price' => $base,'specialprice' => $special],['id = ?' => $skus['ZZZ-SELECTION-00']]);
		$individual = $submit(array_column(array_map(fn($c) => [$c['machine']['sku'],$c['choice']],$compare()['candidates']),1,0)['ZZZ-SELECTION-00']);
		$shownPrice = $stored($individual['id'])['_selection']['bergcold_public']['evidence']['commercial']['public_price'];
		$individual = $draft($individual['id']);
		$check($shownPrice === ['list_price' => $base,'special_price' => $special,'price' => $special,'currency' => 'EUR','discount_percent' => $percent] && !isset($individual['warnings'])
			&& (float)$individual['positions'][0]['price'] === (float)$special && (float)$individual['quote']['subtotal'] === (float)$special,'Individual machine price changed on its way to the draft: '.json_encode([$shownPrice,$individual['positions'][0]['price']]));
	}
	$setPrices();

	// A later price change is shown for review; the documented price stays the starting point and the evidence unchanged.
	$second = $submit($choices['ZZZ-SELECTION-01']); $evidence = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$second['id']]);
	technicalContext(50,500); $db->update('item',['specialprice' => null],['id = ?' => $skus['ZZZ-SELECTION-01']]);
	$quote = $draft($second['id']);
	$check(($quote['warnings'] ?? []) === ['price_changed'] && (float)$quote['positions'][0]['price'] === 10350.0 && str_contains((string)$quote['quote']['notes'],'Aktuell: 11.500,00 EUR') && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$second['id']]) === $evidence,'Price change since the inquiry not shown or applied silently');

	// Disabled price display: nothing is documented or summarized and the draft starts like a position added by hand, with
	// the special price valid today (9540 below the list price of 10600) and without a note on a displayed price.
	technicalContext(50,500); $setPrices(); $service->save($adminSite,array_replace($enabled,['output_fields' => []]),$load()['sha256']);
	$hidden = $compare();
	$check(!array_filter($hidden['candidates'],fn($c) => array_intersect_key($c,array_flip(['base_price','offer_price','discount_percent','currency']))),'Prices shown although disabled');
	$plain = $submit($hidden['candidates'][0]['choice']); $data = $stored($plain['id']);
	$check(!array_key_exists('public_price',$data['_selection']['bergcold_public']['evidence']['commercial']) && $data['_selection']['bergcold_public']['evidence']['commercial']['base_price'] === null,'Hidden price documented');
	$summary = (new Shops_Service_InquirySummary('de_DE',fn($key,$args = []) => $translator->t($key,$args)))->build(json_decode($loadForm($formId)['fields'],true),$data,$db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$plain['id']]));
	$check(!str_contains(json_encode($summary,JSON_UNESCAPED_UNICODE),'Angezeigter Preis'),'Summary shows a price that was not displayed');
	$quote = $draft($plain['id']);
	$check(!isset($quote['warnings']) && (float)$quote['positions'][0]['price'] === 9540.0 && !str_contains((string)$quote['quote']['notes'],'Öffentlich angezeigter Preis'),'Article start price changed for an inquiry without displayed price');

	technicalContext(50,500);
	$db->delete('pricerule',['id = ?' => $rule]);
	foreach($original as $item) $db->update('item',['price' => $item['price'],'specialprice' => $item['specialprice'],'currency' => $item['currency']],['id = ?' => $item['id']]);
	// Publish the regular output fields again before disabling: later tests derive legacy files from the last publication.
	$service->save($adminSite,$enabled,$load()['sha256']); $service->save($adminSite,$input,$load()['sha256']);
	echo "PASS: public list/special prices, invalid/excessive/missing prices and currencies, price-bound choices, documented evidence, summaries in two languages, quote draft basis without double discounts, later price changes and disabled display\n";
})();
