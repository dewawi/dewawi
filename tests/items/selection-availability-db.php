<?php

// Website availability overview: the same release and form binding rules as the public selection, batched for product and
// category pages, without any technical calculation. State: the 45-article form and the five-article form are enabled.
(function() use ($db,$adminSite,$adminItems,$scope,$check,$reject,$service,$store,$ids,$formId,$browserForm,$newForm,$input,$loadForm) {
	$scope(500,$adminSite);
	$available = fn(array $items, array $categories = []) => Shops_Service_SelectionPublication::availability($items,$categories);
	$sample = array_values(array_diff($ids,$adminItems));
	$check(count($sample) >= 3,'Availability fixture lacks articles of only one form');
	[$a,$b,$c] = array_map('intval',$sample);
	// Without a public path of the form no link is offered.
	$check($available([$a])['items'][$a] === ['available' => false,'formid' => null,'method' => null,'path' => null,'reasons' => ['route_unavailable']],'Selection offered without a public form path');
	$db->insert('slug',['parentid' => 0,'shopid' => $adminSite,'module' => 'shops','controller' => 'inquiry','entityid' => $formId,'slug' => 'kaeltemaschine-auslegen','clientid' => 500,'deleted' => 0]); $slug = (int)$db->lastInsertId();
	$expected = ['available' => true,'formid' => $formId,'method' => Items_Service_SelectionMethods::COOLING,'path' => 'kaeltemaschine-auslegen','reasons' => []];
	$result = $available([$a,(string)$b,$a,0,-3]);
	$check(array_keys($result['items']) === [$a,$b] && $result['items'][$a] === $expected && $result['items'][$b] === $expected && $result['categories'] === [],'Released selection not offered for its articles: '.json_encode($result));

	// One query budget for any number of articles and categories (no per-article lookups).
	$profiler = $db->getProfiler(); $count = function(callable $run) use ($profiler) { $profiler->setEnabled(true); $profiler->clear(); $run(); $n = count($profiler->getQueryProfiles() ?: []); $profiler->setEnabled(false); return $n; };
	$categoriesOf = $db->fetchPairs('SELECT id, shopcatid FROM item WHERE '.$db->quoteInto('id IN (?)',$ids));
	$one = $count(fn() => $available([$a])); $many = $count(fn() => $available(array_merge($ids,$adminItems),array_values(array_unique($categoriesOf))));
	$check($many <= $one + 1,'Availability queries grow with the articles: '.$one.' / '.$many);

	// Not published articles, unknown and foreign categories, a foreign tenant and a site without inquiries offer nothing.
	$db->update('item',['shopenabled' => 0],['id = ?' => $c]);
	$check($available([$c])['items'][$c]['reasons'] === ['item_not_published'],'Unpublished article offered');
	$db->update('item',['shopenabled' => 1],['id = ?' => $c]);
	$db->update('category',['activated' => 0],['id = ?' => $categoriesOf[$c]]);
	$hidden = $available([$c],[$categoriesOf[$c]]);
	$check($hidden['items'][$c]['reasons'] === ['item_not_published'] && $hidden['categories'][$categoriesOf[$c]]['reasons'] === ['category_not_published'],'Article of an inactive category offered');
	$db->update('category',['activated' => 1],['id = ?' => $categoriesOf[$c]]);
	$check($available([],[999999999])['categories'][999999999]['reasons'] === ['category_not_published'],'Unknown category offered');
	$scope(200,$adminSite); $foreign = $available([$a],[$categoriesOf[$a]]);
	$check(!$foreign['items'][$a]['available'] && !$foreign['categories'][$categoriesOf[$a]]['available'] && $foreign['items'][$a]['formid'] === null,'Foreign tenant sees the selection: '.json_encode($foreign));
	Zend_Registry::set('SiteContext',new DEEC_Site_Context(['id' => $adminSite,'clientid' => 500],[],['catalog']));
	$check($available([$a])['items'][$a]['reasons'] === ['site_inquiry_unavailable'],'Selection offered on a site without inquiries');
	$scope(500,$adminSite);
	$reject(fn() => $available(range(1,501)),'Unbounded availability request accepted');

	// Categories: all configured articles of a category must lead to the same form.
	$category = $available([],[$categoriesOf[$a]])['categories'][$categoriesOf[$a]];
	$mixed = (bool)$db->fetchOne('SELECT COUNT(*) FROM item WHERE shopcatid = ? AND '.$db->quoteInto('id IN (?)',$adminItems),[$categoriesOf[$a]]);
	$check($mixed ? $category['reasons'] === ['form_ambiguous'] : $category === $expected,'Category availability: '.json_encode($category));

	// A changed form binding, a disabled revision and a second released form for the same article remove the unique offer.
	$bound = $loadForm($formId)['fields']; $changed = json_decode($bound,true); $changed['_settings']['selection']['configuration_revision']++;
	$db->update('shopinquiryform',['fields' => json_encode($changed)],['id = ?' => $formId]);
	$check($available([$a])['items'][$a]['reasons'] === ['selection_not_configured'],'Selection offered with a changed form binding');
	$db->update('shopinquiryform',['fields' => $bound],['id = ?' => $formId]);
	$db->update('shopinquiryform',['deleted' => 1],['id = ?' => $formId]);
	$check($available([$a])['items'][$a]['reasons'] === ['selection_not_configured'],'Selection offered for a deleted form');
	$db->update('shopinquiryform',['deleted' => 0],['id = ?' => $formId]);
	$second = $newForm('Availability second form',Items_Service_SelectionMethods::COOLING);
	technicalContext(50,500); $service->save($adminSite,array_replace($input,['formid' => $second,'enabled' => 1,'items' => [$a]]),'');
	$scope(500,$adminSite); $check($available([$a])['items'][$a]['reasons'] === ['form_ambiguous'] && $available([$b])['items'][$b] === $expected,'Two released forms for one article not ambiguous');
	technicalContext(50,500); $service->save($adminSite,array_replace($input,['formid' => $second,'items' => [$a]]),$store->find(500,$adminSite,$second,Items_Service_SelectionStore::key($adminSite,$second,'bergcold'))['sha256']);
	$scope(500,$adminSite); $check($available([$a])['items'][$a] === $expected,'Disabled second form still blocks the unique offer');
	$db->update('shopinquiryform',['deleted' => 1],['id = ?' => $second]);
	$db->delete('slug',['id = ?' => $slug]);
	technicalContext(50,500);
	echo "PASS: website availability of released product selections for articles and categories (form binding, public path, unique form, publication, tenant, site features, constant queries)\n";
})();
