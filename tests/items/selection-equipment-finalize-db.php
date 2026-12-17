<?php
// Required from selection-configuration-db.php. The equipment choices of an inquiry belong to the machine created for it (its
// first main position), never to the identical machine that happens to come first: copying and reordering move nothing, a
// choice on the copy does not answer the inquiry, and only after the original is deleted does the copy take it over.
(function() use ($db,$machine,$check,$call,$newQuote,$addMaster,$children,$validateQuote) {
	$translate = Zend_Registry::get('DEEC_Translate');
	$quote = $newQuote(); $original = $addMaster($quote);
	$evidence = ['bergcold_public' => ['equipment' => ['machine' => ['itemid' => $machine, 'sku' => 'ZZZ-SELECTION-03'], 'selected' => [], 'supplier' => [['group' => 'Hydraulik']],
		'requirements' => [['type' => 'answer', 'label' => 'Pumpe gewünscht', 'value' => 'Bitte wählen Sie für mich aus', 'groups' => ['Hydraulik'], 'status' => 'supplier']]]]];
	$db->insert('shopinquirydata', ['formid' => 0, 'shopid' => 0, 'token' => bin2hex(random_bytes(16)), 'data' => json_encode(['_selection' => $evidence]), 'quoteid' => $quote, 'clientid' => 500]); $inquiry = (int)$db->lastInsertId();
	$p5 = (int)$db->fetchOne('SELECT id FROM itemopt WHERE parentid = ? AND clientid = ? AND sku = ? AND deleted = 0', [$machine, 500, 'P5']);
	$child = fn(int $master, string $code) => (int)$db->fetchOne('SELECT id FROM quotepos WHERE masterid = ? AND sku = ? AND deleted = 0', [$master, $code]);
	// Main positions the open choice is reported at: finalization errors and warnings, and the notes of the editor.
	$at = function(string $kind) use ($quote, $validateQuote, $translate): array {
		$ids = array_map(fn($issue) => $issue['positionId'], array_filter($validateQuote($quote)[$kind], fn($issue) => str_contains($translate->t($issue['message'], $issue['args']), 'Auswahl in Hydraulik')));
		sort($ids); return array_values(array_unique($ids));
	};
	$notes = function() use ($quote): array {
		$_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
		$request = new Zend_Controller_Request_Http(); $request->setModuleName('sales')->setControllerName('position')->setActionName('index')->setParams(['parent' => 'quote', 'parentid' => $quote, 'type' => 'pos']);
		$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
		$controller = new ConfigurationSalesPositionController($request, $response);
		(new ReflectionMethod($controller, 'buildIndexView'))->invoke($controller);
		$ids = array_keys(array_filter($controller->view->configuration ?? [], fn($texts) => (bool)array_filter($texts, fn($text) => str_contains($text, 'Auswahl in Hydraulik'))));
		sort($ids); return $ids;
	};
	$state = fn() => [$at('errors'), $at('warnings'), $notes()];
	$mains = fn() => array_map('intval', $db->fetchCol('SELECT id FROM quotepos WHERE parentid = ? AND (masterid IS NULL OR masterid = 0) AND deleted = 0 ORDER BY ordering, id', [$quote]));

	$copied = $call('copy', $quote, ['id' => $original]); $copy = (int)($copied['id'] ?? 0);
	$check($copied['ok'] === true && $copy > $original && $call('sort', $quote, ['id' => $copy, 'direction' => 'up'])['ok'] === true && $mains() === [$copy, $original], 'Copy not placed first: '.json_encode([$copied, $mains()]));
	$check($state() === [[$original], [$original], [$original]], 'Open choice of the inquiry moved to the copy placed first: '.json_encode($state()));
	// A pump on the copy (first in order) does not answer the inquiry; one on the original does, the copy stays unchanged.
	$check($call('add', $quote, ['setid' => 0, 'masterid' => $copy, 'optionid' => $p5])['ok'] === true && $state() === [[$original], [$original], [$original]], 'Pump of the copy answered the inquiry: '.json_encode($state()));
	$check($call('add', $quote, ['setid' => 0, 'masterid' => $original, 'optionid' => $p5])['ok'] === true && $state() === [[], [], []] && $children($copy) === ['P5'], 'Pump of the original did not answer the inquiry: '.json_encode($state()));
	// Moving the order again and removing the pump of the copy change nothing; removing the original's pump reopens it there.
	$check($call('sort', $quote, ['id' => $original, 'direction' => 'up'])['ok'] === true && $mains() === [$original, $copy] && $call('delete', $quote, [], ['delete' => 'Yes', 'id' => [$child($copy, 'P5')]])['ok'] === true && $state() === [[], [], []], 'Order or copy changed the answered inquiry');
	$check($call('delete', $quote, [], ['delete' => 'Yes', 'id' => [$child($original, 'P5')]])['ok'] === true && $state() === [[$original], [$original], [$original]], 'Removed pump of the original: '.json_encode($state()));
	// Without the original the remaining machine is responsible.
	$check($call('delete', $quote, [], ['delete' => 'Yes', 'id' => [$original]])['ok'] === true && $mains() === [$copy] && $state() === [[$copy], [$copy], [$copy]], 'Remaining machine not responsible: '.json_encode($state()));
	$db->delete('shopinquirydata', ['id = ?' => $inquiry]); $db->delete('quotepos', ['parentid = ?' => $quote]); $db->delete('quote', ['id = ?' => $quote]);
	echo "PASS: inquiry choices of identical machines stay at the machine of the inquiry after copy and reordering (finalization errors, warnings and editor notes), a choice on the copy answers nothing, the remaining machine takes over after deletion\n";
})();
