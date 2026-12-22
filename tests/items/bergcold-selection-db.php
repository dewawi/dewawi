<?php

(function() use ($db, $service, $work, $root, $encode) {
	require_once __DIR__.'/fixtures/bergcold.php';
	require_once __DIR__.'/fixtures/bergcold-selection.php';
	$count = 0; $check = function($ok, $message) use (&$count) { $count++; if(!$ok) throw new RuntimeException($message); };
	$reject = function($call, $message) use ($check) { try { $call(); } catch(RuntimeException|InvalidArgumentException $e) { $check(true, $message); return; } throw new RuntimeException('Expected rejection: '.$message); };
	$copy = fn($v) => unserialize(serialize($v));
	technicalContext();
	$rights = $db->fetchRow('SELECT * FROM permission WHERE userid = 10 AND deleted = 0');
	$itemsRights = json_decode($rights['items'], true); $itemsRights['technicaldataset'][] = 'review';
	$db->update('permission', ['contacts' => json_encode(['contact' => ['view', 'edit']]), 'items' => json_encode($itemsRights)], ['id = ?' => $rights['id']]);
	$rollout = getenv('DEWAWI_SELECTION_INTERNAL_CLIENTS'); $directoryBefore = getenv('DEWAWI_BERGCOLD_CATALOG_DIR');
	putenv('DEWAWI_SELECTION_INTERNAL_CLIENTS=100,101'); putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$work.'/bergcold-catalogs'); mkdir($work.'/bergcold-catalogs');
	$article = function($sku, $model, $price = null) use ($db) {
		$db->insert('item', ['clientid' => 100, 'catid' => 0, 'shopid' => 0, 'sku' => $sku, 'manufacturersku' => $model, 'title' => 'Synthetic '.$sku, 'price' => $price, 'currency' => $price === null ? null : 'EUR']);
		return (int)$db->lastInsertId();
	};
	$compressorId = $article('BERG-SELECT-COMP', 'BERG-SELECT-COMP');
	$a = bergcoldPolynomial('fixture:bergcold-selection:a', '10', '2'); $a->data->model = 'BERG-SELECT-COMP';
	$b = bergcoldPolynomial('fixture:bergcold-selection:b', '20', '5'); $b->data->model = 'BERG-SELECT-COMP';
	$curves = [];
	foreach([$a, $b] as $record) $curves[] = $service->importJson($encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$record]]))['revisions']['technicaldataset:'.$record->dataset_key.'@1'];
	$catalog = bergcoldCatalog([$curves[0]]); $catalog->catalog_key = 'fixture:bergcold-selection'; $catalog->machines = []; $machineIds = [];
	foreach([1 => 'ARN-DEMO-1', 2 => 'SRS-DEMO-2', 4 => 'TGS-DEMO-4', 8 => 'ARN-DEMO-8'] as $quantity => $sku) {
		$machineIds[$sku] = $article($sku, $sku, $quantity === 4 ? '1200.1250' : null);
		$entry = bergcoldCatalog(array_fill(0, $quantity, $curves[0]))->machines[0]; $entry->sku = $entry->manufacturersku = $sku;
		$entry->circuit_count = max(1, intdiv($quantity, 2)); $entry->circuit_source_locator = 'synthetic circuit evidence';
		foreach($entry->compressors as $compressor) $compressor->sku = $compressor->manufacturersku = 'BERG-SELECT-COMP';
		$catalog->machines[] = $entry;
	}
	$partial = $copy($catalog->machines[2]); $partial->stage_key = 'partial'; $partial->compressors = array_slice($partial->compressors, 0, 2); $catalog->machines[] = $partial;
	$mixed = $copy($catalog->machines[1]); $mixed->stage_key = 'mixed'; $mixed->compressors[1]->polynomial = (object)['dataset_key' => $curves[1]['key'], 'revision' => 1, 'sha256' => $curves[1]['sha256']]; $catalog->machines[] = $mixed;
	$db->insert('currency', ['clientid' => 100, 'code' => 'EUR', 'name' => 'Synthetic Euro', 'symbol' => 'EUR']);
	$path = $work.'/bergcold-catalogs/100-'.hash('sha256', $catalog->catalog_key).'-r1.json'; file_put_contents($path, $encode($catalog));
	$form = bergcoldSelectionForm($catalog); $normalized = Shops_Model_FormConfig::normalize($form);
	$db->insert('shop', ['clientid' => 100, 'title' => 'Synthetic BERGCOLD']); $shopId = (int)$db->lastInsertId();
	$db->insert('shopinquiryform', ['clientid' => 100, 'shopid' => $shopId, 'fields' => json_encode($form), 'title' => 'Synthetic BERGCOLD selection']); $formId = (int)$db->lastInsertId();
	$values = ['water' => '10', 'ambient' => '35', 'load' => '35', 'email' => 'bergcold@example.test', 'privacy' => '1', 'bergcold_choice' => ''];
	$shopSelection = new Shops_Service_InquirySelection();
	$public = $shopSelection->evaluate($normalized, $form['_settings'], $values, []);
	$check(!$public['eligible'] && !$public['invalid'] && !$public['candidates'] && in_array('bergcold_publication_required', $public['reasons'], true), 'Public gate missing');
	$data = $values + ['_selection' => ['method' => 'bergcold', 'eligible' => false, 'reasons' => $public['reasons']]];
	$db->insert('shopinquirydata', ['clientid' => 100, 'shopid' => $shopId, 'formid' => $formId, 'token' => bin2hex(random_bytes(16)), 'data' => json_encode($data), 'status' => 'new']); $inquiryId = (int)$db->lastInsertId();
	$internal = new Contacts_Service_InquiryBergcold(); $candidates = (new Items_Service_BergcoldSelection())->compare($catalog, $public['inputs'])['candidates'];
	$check(count($candidates) === 6, 'Comparison silently limited results');
	$check(array_column($candidates, 'cooling_capacity_kW') === [31.0, 42.0, 21.0, 21.0, 10.5, 84.0], 'Deterministic ranking or below-target results missing');
	$check(array_unique(array_column($candidates, 'compressor_count')) === [2, 4, 4 => 1, 5 => 8], 'Compressor counts 1/2/4/8 missing');
	$check($candidates[0]['power_input_kW'] === 8.0 && $candidates[0]['compressor_cop'] === 31.0 / 8.0, 'COP not from sums');
	$check($candidates[0]['deviation_kW'] === -4.0 && abs($candidates[0]['deviation_percent'] - (-4 / 35 * 100)) < 1e-12, 'Deviation incorrect');
	$check($candidates[0]['commercial']['base_price'] === null && $candidates[1]['commercial']['base_price'] === '1200.1250', 'Missing price fabricated or current base price lost');
	$check($candidates[1]['circuit_count'] === 2 && $candidates[1]['circuit_source_locator'] !== null, 'Circuit evidence missing');
	$bad = $copy($catalog); unset($bad->machines[0]->circuit_source_locator); $reject(fn() => (new Items_Service_Bergcold())->catalog($bad), 'Unproven circuit count accepted');
	require_once __DIR__.'/fixtures/bergcold-attributes.php';
	$assignments = [];
	foreach([1 => 'ARN-DEMO-1', 2 => 'SRS-DEMO-2', 4 => 'TGS-DEMO-4', 8 => 'ARN-DEMO-8'] as $quantity => $sku) $assignments[$sku] = ['BERG-SELECT-COMP', $quantity, max(1, intdiv($quantity, 2)), 'fixture-fluid'];
	bergcoldImportAttributes($assignments);
	$archive = bergcoldAttributeArchive($compressorId, $copy($a));
	$internalCurveId = (int)$db->fetchOne('SELECT id FROM technicaldataset WHERE clientid = 100 AND dataset_key = ? AND revision = ?', [$archive['record']->dataset_key, $archive['reference']->revision]);
	$opened = $internal->open($inquiryId); $candidates = $opened['comparison']['candidates'];
	$check(count($candidates) === 4 && array_column($candidates, 'cooling_capacity_kW') === [42.0, 21.0, 10.5, 84.0], 'Attribute-backed full-load comparison');
	putenv('DEWAWI_BERGCOLD_CATALOG_DIR'); $check(count($internal->open($inquiryId)['comparison']['candidates']) === 4, 'Internal comparison requires a JSON directory'); putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$work.'/bergcold-catalogs');
	$changed = $copy($catalog); $changed->revision = 2; file_put_contents($path, $encode($changed));
	$check(array_column($internal->open($inquiryId)['comparison']['candidates'], 'selection_sha256') === array_column($candidates, 'selection_sha256'), 'Internal comparison still depends on manual JSON'); file_put_contents($path, $encode($catalog));
	$before = $db->fetchAll('SELECT * FROM shopinquirydata ORDER BY id');
	$large = $data; $large['message'] = str_repeat('x', 63000); $largeJson = json_encode($large);
	$db->update('shopinquirydata', ['data' => $largeJson], ['id = ?' => $inquiryId]);
	$reject(fn() => $internal->save($inquiryId, $candidates[0]['selection_sha256']), 'TEXT column storage budget');
	$check($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$inquiryId]) === $largeJson, 'Storage budget failure truncated original inquiry');
	$db->update('shopinquirydata', ['data' => json_encode($data)], ['id = ?' => $inquiryId]);
	$reject(fn() => $internal->save($inquiryId, str_repeat('0', 64)), 'Forged choice');
	$db->update('item', ['price' => '1300'], ['id = ?' => $machineIds['TGS-DEMO-4']]);
	$reject(fn() => $internal->save($inquiryId, $candidates[0]['selection_sha256']), 'Stale commercial state');
	$db->update('item', ['price' => '1200.1250'], ['id = ?' => $machineIds['TGS-DEMO-4']]);
	$db->update('technicaldataset', ['status' => 'withdrawn'], ['id = ?' => $internalCurveId]);
	$reject(fn() => $internal->save($inquiryId, $candidates[0]['selection_sha256']), 'Withdrawn curve');
	$db->update('technicaldataset', ['status' => 'draft'], ['id = ?' => $internalCurveId]);
	$check($before === $db->fetchAll('SELECT * FROM shopinquirydata ORDER BY id'), 'Rejected choice changed inquiry');
	$bad = $copy($catalog); $bad->machines[0]->compressors[0]->sku = 'MISSING';
	$comparison = (new Items_Service_BergcoldSelection())->compare($bad, $public['inputs']);
	$check(count($comparison['candidates']) === 5 && count($comparison['rejected']) === 1, 'Missing mapping hides unrelated models');
	$duplicate = $article('ARN-DEMO-1', 'ARN-DEMO-1');
	$check(count((new Items_Service_BergcoldSelection())->compare($catalog, $public['inputs'])['candidates']) === 5, 'Ambiguous article chosen'); $db->delete('item', ['id = ?' => $duplicate]);
	$db->update('item', ['clientid' => 200], ['id = ?' => $machineIds['ARN-DEMO-1']]);
	$check(count((new Items_Service_BergcoldSelection())->compare($catalog, $public['inputs'])['candidates']) === 5, 'Foreign product exposed'); $db->update('item', ['clientid' => 100], ['id = ?' => $machineIds['ARN-DEMO-1']]);
	$bad = $copy($catalog); $bad->machines[] = $copy($bad->machines[0]); $reject(fn() => (new Items_Service_BergcoldSelection())->compare($bad, $public['inputs']), 'Ambiguous catalog');
	foreach([['load' => '0'], ['water' => 'NaN'], ['water' => '60'], ['ambient' => ['35']], ['bergcold_choice' => $candidates[0]['selection_sha256']]] as $bad) $check($shopSelection->evaluate($normalized, $form['_settings'], array_replace($values, $bad), [])['invalid'], 'Invalid public input/selection accepted');
	foreach(['automatic_quote' => true, 'water_field' => 'email', 'catalog_sha256' => 'bad'] as $key => $value) { $bad = $form; $bad['_settings']['selection'][$key] = $value; $reject(fn() => Shops_Model_FormConfig::normalize($bad), 'Unsafe form configuration'); }
	$permission = $db->fetchRow('SELECT * FROM permission WHERE userid = 10');
	foreach(['import', 'view', 'review'] as $action) {
		$r = $itemsRights; $r['technicaldataset'] = array_values(array_diff($r['technicaldataset'], [$action])); $db->update('permission', ['items' => json_encode($r)], ['id = ?' => $rights['id']]);
		$reject(fn() => $internal->open($inquiryId), 'Missing technical '.$action);
	}
	$db->update('permission', ['items' => $permission['items']], ['id = ?' => $rights['id']]);
	$db->update('permission', ['contacts' => json_encode(['contact' => ['view']])], ['id = ?' => $rights['id']]);
	$reject(fn() => $internal->save($inquiryId, $candidates[0]['selection_sha256']), 'Read-only contact modified inquiry');
	$db->update('permission', ['contacts' => $permission['contacts']], ['id = ?' => $rights['id']]);
	putenv('DEWAWI_SELECTION_INTERNAL_CLIENTS=200'); $reject(fn() => $internal->open($inquiryId), 'Rollout gate'); putenv('DEWAWI_SELECTION_INTERNAL_CLIENTS=100,101');
	technicalContext(20, 200); $reject(fn() => $internal->open($inquiryId), 'Foreign tenant'); technicalContext();
	Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => $shopId, 'clientid' => 100], [], ['inquiry', 'catalog']));
	$reject(fn() => $internal->open($inquiryId), 'Site cannot use private selection');
	$check(!$shopSelection->evaluate($normalized, $form['_settings'], $values, [])['candidates'], 'Public access exposes private candidates'); technicalContext();
	Zend_Auth::getInstance()->clearIdentity(); $reject(fn() => $internal->open($inquiryId), 'Guest'); technicalContext();
	$view = new Zend_View(); $view->addScriptPath($root.'/application/modules/contacts/views/scripts');
	Zend_Registry::set('Zend_Translate', new Zend_Translate('array', array_merge(require $root.'/languages/de_DE/default/messages.php', require $root.'/languages/de_DE/contacts/inquiry.php'), 'de'));
	$html = $view->partial('inquiry/bergcold.phtml', ['bergcold' => $opened, 'technicalToken' => 'fixture']);
	$limited = $copy($opened); $limited['comparison']['rejected'] = [['sku' => 'ARN-LIMIT', 'stage_key' => 'full', 'reasons' => ['frost_evaporating_temperature_below_freezing_point', 'compressor1:fixed_temperature_approaches_are_assumptions']],
		['sku' => 'TGS-LIMIT', 'stage_key' => 'full', 'reasons' => ['compressor1:outside_operating_envelope', 'compressor1:machine_performance_not_released']]];
	$limits = strstr($view->partial('inquiry/bergcold.phtml', ['bergcold' => $limited, 'technicalToken' => 'fixture']), 'ARN-LIMIT');
	$check(str_contains($limits, 'ARN-LIMIT / full: Frostgefahr') && str_contains($limits, 'TGS-LIMIT / full: Betriebspunkt außerhalb der Einsatzgrenzen') && substr_count($limits, '<summary>Prüfgründe</summary>') === 2
		&& !str_contains($limits, 'fixed_temperature_approaches_are_assumptions') && !str_contains($limits, 'machine_performance_not_released') && !str_contains($limits, 'SELECTION_LIMIT_'), 'Rejected inquiry machines without readable main limit');
	$noted = $copy($opened); foreach($noted['comparison']['candidates'] as &$c) $c['technical']['reasons'] = ['fixed_temperature_approaches_are_assumptions', 'compressor1:revision_not_approved']; unset($c);
	$notes = $view->partial('inquiry/bergcold.phtml', ['bergcold' => $noted, 'technicalToken' => 'fixture']);
	$check(count($noted['comparison']['candidates']) >= 2 && substr_count($notes, 'Technische Daten noch nicht geprüft und freigegeben.') === 1 && str_contains($notes, 'dw-alert--warning') && !str_contains($notes, 'fixed_temperature_approaches_are_assumptions') && str_contains($notes, '<li>compressor1:revision_not_approved</li>'), 'Shared review note of inquiry candidates');
	// Only the Te / Tc values: the evidence beside them holds hexadecimal hashes that may contain such sequences.
	$check(preg_match_all('#<dt>Te / Tc</dt><dd>([^<]*)</dd>#u', $html, $points) && !preg_grep('#^5[,.]0 °C / 50[,.]0 °C$#u', $points[1], PREG_GREP_INVERT), 'Te / Tc of inquiry candidates not as a locale number');
	$check(str_contains($html, 'ARN-DEMO-8') && str_contains($html, 'unter Bedarf') && str_contains($html, 'nicht verfügbar') && !str_contains($html, 'coefficients_C0_to_C9'), 'Candidate rendering or private payload minimization');
	$escaped = $copy($opened); $escaped['comparison']['candidates'][0]['machine']['title'] = '<script>window.bergcoldInjected=true</script>';
	$check(!str_contains($view->partial('inquiry/bergcold.phtml', ['bergcold' => $escaped]), '<script>'), 'Candidate XSS');
	require_once $root.'/application/modules/contacts/controllers/InquiryController.php';
	if(!class_exists('BergcoldInquiryControllerTest', false)) { class BergcoldInquiryControllerTest extends Contacts_InquiryController { public function init() { $this->view = new Zend_View(); } } }
	$dispatch = function($post = null) use ($inquiryId) {
		$request = new Zend_Controller_Request_HttpTestCase(); $request->clearQuery()->clearPost()->setMethod($post === null ? 'GET' : 'POST')->setParam('id', $inquiryId);
		if($post === null) $request->setQuery(['bergcold' => '1']); else $request->setPost($post);
		$response = new Zend_Controller_Response_HttpTestCase(); $controller = new BergcoldInquiryControllerTest($request, $response); $controller->selectAction(); return [$controller->view, $response];
	};
	[$page, $response] = $dispatch(); $check($response->getHttpResponseCode() === 200, 'Private controller GET');
	[, $response] = $dispatch(['bergcold' => '1', 'choice' => $candidates[0]['selection_sha256']]); $check($response->getHttpResponseCode() === 403, 'CSRF bypass');
	[, $response] = $dispatch(['bergcold' => '1', 'technical_csrf' => $page->technicalToken, 'choice' => $candidates[0]['selection_sha256'], 'price' => '1']); $check($response->getHttpResponseCode() === 422, 'Submitted price accepted');
	$choice = $candidates[0]['selection_sha256'];
	$saved = $internal->save($inquiryId, $choice); $savedRow = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$inquiryId]);
	$check($saved['original_inputs'] === ['water_outlet_degC' => '10', 'ambient_degC' => '35', 'required_cooling_kW' => '35'] && $saved['evidence']['point']['Te_degC'] === '5', 'Original inputs or Te missing in evidence');
	$check($internal->save($inquiryId, $choice) == $saved && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$inquiryId]) === $savedRow, 'Replay modified saved snapshot');
	$marker = $db->fetchRow("SELECT * FROM itematr WHERE clientid = 100 AND parentid = ? AND title = 'Auslegungsverfahren' AND deleted = 0", [$machineIds['TGS-DEMO-4']]);
	$db->update('itematr', ['description' => 'other'], ['id = ?' => $marker['id']]);
	$check($internal->open($inquiryId)['saved']['evidence']['cooling_capacity_kW'] === 42.0 && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$inquiryId]) === $savedRow, 'Removed opt-in changed historical Inquiry');
	$check(count((new Items_Service_BergcoldAttributes())->compare($public['inputs'])['candidates']) === 3, 'Removed opt-in still participates in new calculations');
	$db->update('itematr', ['description' => $marker['description']], ['id = ?' => $marker['id']]);
	$qty = $db->fetchRow("SELECT * FROM itematr WHERE clientid = 100 AND parentid = ? AND title = 'Verdichteranzahl' AND deleted = 0", [$machineIds['TGS-DEMO-4']]);
	$db->update('itematr', ['description' => '8'], ['id = ?' => $qty['id']]);
	$check($internal->open($inquiryId)['saved']['evidence']['cooling_capacity_kW'] === 42.0 && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$inquiryId]) === $savedRow, 'Attribute update changed historical Inquiry');
	$fresh = (new Items_Service_BergcoldAttributes())->compare($public['inputs']);
	$check(count(array_filter($fresh['candidates'], fn($c) => $c['machine']['sku'] === 'TGS-DEMO-4' && $c['cooling_capacity_kW'] === 84.0)) === 1, 'New calculation ignored updated attributes');
	$db->update('itematr', ['description' => $qty['description']], ['id = ?' => $qty['id']]);
	$reject(fn() => $internal->save($inquiryId, $candidates[1]['selection_sha256']), 'Immutable choice overwritten');
	$db->update('technicaldataset', ['status' => 'withdrawn'], ['id = ?' => $internalCurveId]);
	$check($internal->open($inquiryId)['saved']['evidence']['cooling_capacity_kW'] === 42.0 && $internal->save($inquiryId, $choice) == $saved, 'Historical snapshot recalculated');
	$db->update('technicaldataset', ['status' => 'draft'], ['id = ?' => $internalCurveId]);
	$check(strlen($savedRow) < 70000 && !str_contains($savedRow, 'coefficients_C0_to_C9') && json_decode($savedRow, true)['email'] === $values['email'], 'Unbounded evidence, raw dataset or contact mutation');
	$changed = json_decode($savedRow, true); $changed['_selection']['bergcold']['evidence']['cooling_capacity_kW'] = 999;
	$db->update('shopinquirydata', ['data' => json_encode($changed)], ['id = ?' => $inquiryId]); $reject(fn() => $internal->open($inquiryId), 'Tampered evidence accepted');
	$db->update('shopinquirydata', ['data' => $savedRow], ['id = ?' => $inquiryId]);
	$db->update('shopinquirydata', ['data' => json_encode(json_decode($savedRow, true))], ['id = ?' => $inquiryId]);
	$check((float)$internal->open($inquiryId)['saved']['evidence']['cooling_capacity_kW'] === 42.0 && $internal->save($inquiryId, $choice) == $saved, 'Ordinary Inquiry JSON round-trip invalidated evidence');
	$db->update('shopinquirydata', ['data' => $savedRow], ['id = ?' => $inquiryId]);
	$db->update('shopinquiryform', ['fields' => '{}'], ['id = ?' => $formId]);
	$check($internal->open($inquiryId)['saved']['evidence']['cooling_capacity_kW'] === 42.0, 'Historical evidence depends on current form');
	$db->update('shopinquiryform', ['fields' => json_encode($form)], ['id = ?' => $formId]);
	$previewIds = [];
	foreach(range(1, 3) as $n) {
		$db->insert('shopinquirydata', ['clientid' => 100, 'shopid' => $shopId, 'formid' => $formId, 'token' => bin2hex(random_bytes(16)), 'data' => json_encode($data), 'status' => 'new']); $previewIds[] = (int)$db->lastInsertId();
	}
	$db->update('shopinquirydata', ['data' => $savedRow], ['id = ?' => $previewIds[0]]);
	$reject(fn() => $internal->open($previewIds[0]), 'Snapshot copied to another inquiry'); $db->update('shopinquirydata', ['data' => json_encode($data)], ['id = ?' => $previewIds[0]]);
	$reject(fn() => $internal->save($previewIds[0], $choice), 'Choice token reused for another inquiry');
	$previewChoice = $internal->open($previewIds[0])['comparison']['candidates'][0]['selection_sha256'];
	$db->update('shopinquirydata', ['status' => 'completed'], ['id = ?' => $previewIds[0]]);
	$reject(fn() => $internal->save($previewIds[0], $previewChoice), 'Finalized inquiry modified'); $db->update('shopinquirydata', ['status' => 'new'], ['id = ?' => $previewIds[0]]);
	require __DIR__.'/inquiry-sizing-db.php';
	require_once $root.'/application/modules/shops/controllers/InquiryController.php';
	class BergcoldPublicSessionTest extends Shops_InquiryController {
		public function init() { $this->session = new Zend_Session_Namespace('BergcoldPublicSessionTest'); $this->formDataSession = new stdClass(); }
		public function finish(array $data): array { $this->completeInquiry($data, null, null, true); return $this->session->submittedData; }
	}
	$publicController = new BergcoldPublicSessionTest(new Zend_Controller_Request_HttpTestCase(), new Zend_Controller_Response_HttpTestCase());
	$check(!isset($publicController->finish(json_decode($savedRow, true))['_selection']), 'Public replay session includes private evidence');
	$db->update('permission', ['items' => $rights['items'], 'contacts' => $rights['contacts']], ['id = ?' => $rights['id']]);
	putenv('DEWAWI_SELECTION_INTERNAL_CLIENTS'.($rollout === false ? '' : '='.$rollout)); putenv('DEWAWI_BERGCOLD_CATALOG_DIR'.($directoryBefore === false ? '' : '='.$directoryBefore));
	// Browser fixtures run after PHP assertions and remain confined to this disposable database.
	$db->update('permission', ['items' => json_encode($itemsRights), 'contacts' => json_encode(['contact' => ['view', 'edit']])], ['id = ?' => $rights['id']]);
	file_put_contents($work.'/bergcold-selection.json', json_encode(['inquiryid' => $inquiryId, 'previewids' => $previewIds, 'formid' => $formId, 'shopid' => $shopId, 'catalog_dir' => $work.'/bergcold-catalogs']));
	echo "PASS: $count BERGCOLD selection/inquiry checks (all mapped stages, 1/2/4/8 compressors, ranking, private/public gates, revalidation, immutable evidence and replay)\n";
})();
