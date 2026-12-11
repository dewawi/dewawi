<?php

// Only included by the disposable technical database suite.
return (function() use ($db, $admin, $adminSite, $adminForm, $adminCategory, $settingsInput, $adminAssignments, $unboundForm, $check, $reject, $assignments) {
	$sourceAssignments = array_values($assignments);
	$categories = $machineIds = $assignments = [];
	foreach(range(1, 3) as $group) {
		$db->insert('category', ['clientid' => 500, 'shopid' => $adminSite, 'type' => 'shop', 'activated' => 1, 'title' => 'Selection group '.$group]);
		$categories[] = (int)$db->lastInsertId();
	}
	$db->beginTransaction();
	foreach(range(1, 1010) as $n) $db->insert('item', ['clientid' => 500, 'sku' => 'AAA-UNRELATED-'.str_pad($n, 4, '0', STR_PAD_LEFT), 'title' => 'Unrelated shop article', 'shopid' => $adminSite, 'shopcatid' => $categories[0], 'shopenabled' => 1]);
	foreach(range(0, 44) as $n) {
		$sku = 'ZZZ-SELECTION-'.str_pad($n, 2, '0', STR_PAD_LEFT);
		$db->insert('item', ['clientid' => 500, 'sku' => $sku, 'manufacturersku' => $sku, 'title' => 'Synthetic selection machine '.$n.' R454B', 'shopid' => $adminSite, 'shopcatid' => $categories[intdiv($n, 15)], 'shopenabled' => 1]);
		$machineIds[] = (int)$db->lastInsertId(); $assignments[$sku] = $sourceAssignments[$n];
	}
	$db->commit(); bergcoldImportAttributes($assignments);
	$db->insert('shopinquiryform', ['clientid' => 500, 'shopid' => $adminSite, 'title' => 'Complete selection fixture', 'fields' => json_encode($unboundForm)]); $formId = (int)$db->lastInsertId();
	$input = array_replace($settingsInput, ['formid' => $formId, 'categories' => $categories]);
	$options = $admin->options($adminSite, $formId);
	$check($options['browse']['total'] === 50 && count($options['machines']) === 25 && !str_contains(json_encode($options['machines']), 'AAA-UNRELATED'), 'Unrelated products displace technical candidates');
	$filtered = $admin->options($adminSite, $formId, ['machine_query' => 'Synthetic selection machine', 'machine_category' => $categories[2]], [$machineIds[0]]);
	$check($filtered['browse']['total'] === 15 && $filtered['selected'][0]['id'] == $machineIds[0] && $filtered['selected'][0]['available'], 'Search/category filter lost off-page selection');
	$last = $admin->options($adminSite, $formId, ['machine_page' => 2], [$machineIds[0]]);
	$check(count($last['machines']) === 25 && $last['selected'][0]['id'] == $machineIds[0], 'Pagination lost selection');
	$plan = $admin->preview($adminSite, $input);
	$check($plan['binding']['input']['machines'] === $machineIds && count($plan['binding']['prepared']['catalog']->machines) === 45, 'Category expansion truncated the 45-machine selection');
	$explicit = array_replace($input, ['categories' => [], 'machines' => [$machineIds[44]]]);
	$check($admin->preview($adminSite, $explicit)['binding']['input']['machines'] === [$machineIds[44]], 'Explicit ID after the former alphabetical limit rejected');

	// Recognizable but incomplete records stay visible and explain their validation failure.
	$db->insert('category', ['clientid' => 500, 'shopid' => $adminSite, 'type' => 'shop', 'activated' => 1, 'title' => 'Incomplete selection']); $incompleteCategory = (int)$db->lastInsertId();
	$sku = 'ZZZ-INCOMPLETE-SELECTION';
	$db->insert('item', ['clientid' => 500, 'sku' => $sku, 'manufacturersku' => $sku, 'shopid' => $adminSite, 'shopcatid' => $incompleteCategory, 'shopenabled' => 1]); $incompleteId = (int)$db->lastInsertId();
	bergcoldImportAttributes([$sku => reset($adminAssignments)]);
	$db->update('itematr', ['deleted' => 1], ['parentid = ?' => $incompleteId, 'title = ?' => 'Verdichteranzahl']);
	$incomplete = $admin->options($adminSite, $formId, ['machine_query' => $sku]);
	$check(count($incomplete['machines']) === 1 && $incomplete['diagnostics'][$incompleteId]['state'] === 'incomplete' && in_array('BERGCOLD_ATTRIBUTE_MISSING', $incomplete['diagnostics'][$incompleteId]['reasons']), 'Incomplete candidate disappeared or lacks actionable diagnosis');
	$reject(fn() => $admin->preview($adminSite, array_replace($input, ['categories' => [$incompleteCategory]])), 'Incomplete category generated a partial publication');
	$db->update('itematr', ['deleted' => 0], ['parentid = ?' => $incompleteId, 'title = ?' => 'Verdichteranzahl']);
	$db->update('itematr', ['deleted' => 1], ['parentid = ?' => $incompleteId, 'title = ?' => 'Auslegungsverfahren']);
	$missingOptIn = $admin->options($adminSite, $formId, ['machine_query' => $sku]);
	$check(count($missingOptIn['machines']) === 1 && in_array('BERGCOLD_ATTRIBUTE_OPT_IN', $missingOptIn['diagnostics'][$incompleteId]['reasons']), 'Recognizable machine without opt-in disappeared');
	$db->update('itematr', ['deleted' => 0], ['parentid = ?' => $incompleteId, 'title = ?' => 'Auslegungsverfahren']);
	$originalCompressor = reset($adminAssignments)[0];
	$db->update('itematr', ['description' => 'MISSING-SELECTION-COMPRESSOR'], ['parentid = ?' => $incompleteId, 'title = ?' => 'Verdichtermodell']);
	$missingCompressor = $admin->options($adminSite, $formId, ['machine_query' => $sku]);
	$check(in_array('BERGCOLD_ATTRIBUTE_COMPRESSOR', $missingCompressor['diagnostics'][$incompleteId]['reasons']), 'Missing compressor diagnosis unavailable');
	$db->insert('item', ['clientid' => 500, 'sku' => 'SELECTION-NO-ACTIVE', 'manufacturersku' => 'SYNTHETIC-NO-ACTIVE']);
	$db->update('itematr', ['description' => 'SELECTION-NO-ACTIVE'], ['parentid = ?' => $incompleteId, 'title = ?' => 'Verdichtermodell']);
	$missingActive = $admin->options($adminSite, $formId, ['machine_query' => $sku]);
	$check(in_array('BERGCOLD_ATTRIBUTE_ACTIVE', $missingActive['diagnostics'][$incompleteId]['reasons']), 'Missing active revision diagnosis unavailable');
	$db->update('itematr', ['description' => $originalCompressor], ['parentid = ?' => $incompleteId, 'title = ?' => 'Verdichtermodell']);
	$db->update('itematr', ['deleted' => 1], ['parentid = ?' => $incompleteId, 'title = ?' => 'Verdichteranzahl']);


	// The limit is applied to the complete intended category, before archive evaluation.
	$db->insert('category', ['clientid' => 500, 'shopid' => $adminSite, 'type' => 'shop', 'activated' => 1, 'title' => 'Oversized selection']); $oversized = (int)$db->lastInsertId(); $extraIds = [];
	foreach(range(1, 101) as $n) {
		$db->insert('item', ['clientid' => 500, 'sku' => 'LIMIT-SELECTION-'.$n, 'shopid' => $adminSite, 'shopcatid' => $oversized, 'shopenabled' => 1]); $id = (int)$db->lastInsertId(); $extraIds[] = $id;
		$db->insert('itematrset', ['clientid' => 500, 'parentid' => $id, 'title' => 'Maschinenaufbau']); $groupId = (int)$db->lastInsertId();
		$db->insert('itematr', ['clientid' => 500, 'parentid' => $id, 'itemid' => $id, 'atrsetid' => $groupId, 'title' => 'Auslegungsverfahren', 'description' => 'bergcold']);
	}
	try { $admin->preview($adminSite, array_replace($input, ['categories' => [$oversized]])); throw new RuntimeException('Oversized selection accepted'); }
	catch(DomainException $e) { $check($e->getMessage() === 'ADMIN_BERGCOLD_SELECTION_LIMIT', 'Limit failed without an explicit error'); }
	$check(count($admin->preview($adminSite, $input)['binding']['prepared']['catalog']->machines) === 45, 'Unselected opt-ins exceed the scoped resolver limit');
	$db->update('item', ['deleted' => 1], ['id IN (?)' => $extraIds]);
	foreach([['shopenabled' => 0], ['deleted' => 1], ['shopid' => $adminSite+10000], ['clientid' => 200]] as $change) {
		$db->update('item', $change, ['id = ?' => $machineIds[44]]);
		$reject(fn() => $admin->preview($adminSite, $explicit), 'Unavailable/foreign machine accepted');
		if(isset($change['clientid'])) {
			$foreignSelection = $admin->options($adminSite, $formId, ['machine_query' => 'no candidate'], [$machineIds[44]]);
			$check($foreignSelection['selected'][0]['title'] === '' && !$foreignSelection['selected'][0]['available'], 'Saved selection leaked foreign tenant article metadata');
		}
		$db->update('item', array_intersect_key(['shopenabled' => 1, 'deleted' => 0, 'shopid' => $adminSite, 'clientid' => 500], $change), ['id = ?' => $machineIds[44]]);
	}
	$admin->publish($adminSite, $plan, true);
	$loaded = $admin->options($adminSite, $formId, ['machine_query' => 'no matching item']);
	$check(count($loaded['selected']) === 45 && $loaded['browse']['total'] === 0 && $loaded['values']['machines'] === $machineIds && $loaded['values']['ranges'] == $plan['binding']['input']['ranges'], 'Published settings or filtered selections lost');
	$db->update('item', ['shopenabled' => 0], ['id = ?' => $machineIds[44]]);
	$loaded = $admin->options($adminSite, $formId);
	$check(count($loaded['selected']) === 45 && !$loaded['selected'][44]['available'], 'Unavailable previously selected machine silently disappeared');
	$db->update('item', ['shopenabled' => 1], ['id = ?' => $machineIds[44]]);
	$admin->revoke($adminSite, $formId);
	// Keep independent global-discovery browser fixtures unchanged until selection UI tests restore these rows.
	$db->update('item', ['deleted' => 1], ['id IN (?)' => array_merge($machineIds, [$incompleteId])]);
	echo "PASS: publication selection beyond 1001 articles, 45 machines/three categories, scoped readiness, limits, invalid saved selections and isolation\n";
	return ['formid' => $formId, 'machines' => $machineIds, 'categories' => $categories, 'incomplete' => $incompleteId];
})();
