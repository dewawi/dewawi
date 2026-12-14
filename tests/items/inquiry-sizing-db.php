<?php

// Internal sizing without a public inquiry reuses the stored inquiry, comparison, evidence and quote workflow.
(function() use ($db, $check, $reject, $internal, $opened, $rights, $permission) {
	$sizing = new Contacts_Service_InquirySizing();
	$good = ['medium' => 'water', 'water_outlet' => '10', 'ambient' => '35', 'required_cooling' => '35'];
	$db->insert('contact', ['contactid' => 9800, 'catid' => 0, 'clientid' => 100, 'name1' => 'Synthetic internal sizing customer']); $contactId = (int)$db->lastInsertId();
	$db->insert('contact', ['contactid' => 9801, 'catid' => 0, 'clientid' => 200, 'name1' => 'Synthetic foreign customer']); $foreignContact = (int)$db->lastInsertId();
	$count = fn() => (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	$before = $count();
	foreach([['water_outlet' => ''], ['required_cooling' => '0'], ['water_outlet' => 'NaN'], ['water_outlet' => '60'], ['ambient' => ['35']], ['reference' => str_repeat('x', 256)], ['medium' => ''], ['medium' => 'Wasser'], ['medium' => 'brine']] as $bad) $reject(fn() => $sizing->create(array_replace($good, $bad)), 'Invalid internal sizing input stored');
	foreach([999999, $foreignContact, -1] as $contact) $reject(fn() => $sizing->create($good, $contact), 'Unavailable customer assigned to internal sizing');
	putenv('DEWAWI_SELECTION_INTERNAL_CLIENTS=200'); $reject(fn() => $sizing->create($good), 'Internal sizing outside rollout'); putenv('DEWAWI_SELECTION_INTERNAL_CLIENTS=100,101');
	$db->update('permission', ['contacts' => json_encode(['contact' => ['view']])], ['id = ?' => $rights['id']]);
	$reject(fn() => $sizing->create($good), 'Read-only user created internal sizing');
	$db->update('permission', ['contacts' => $permission['contacts']], ['id = ?' => $rights['id']]);
	$check($count() === $before, 'Rejected internal sizing wrote data');

	// Only the documented fields are stored; shop, form or marker values in the input are ignored.
	$id = $sizing->create($good + ['reference' => 'Synthetic project', 'message' => 'Internal note', 'shopid' => '5', 'formid' => '7', '_source' => 'public', '_selection' => 'x'], $contactId);
	$row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?', [$id]); $data = json_decode($row['data'], true);
	$check((int)$row['formid'] === 0 && (int)$row['shopid'] === 0 && (int)$row['clientid'] === 100 && (int)$row['contactid'] === $contactId && $row['status'] === 'in_progress' && empty($row['quoteid']), 'Internal sizing not stored as an inquiry record');
	$check(array_keys($data) === ['medium', 'water_outlet', 'ambient', 'required_cooling', 'reference', 'message', '_source', '_selection'] && $data['_source'] === 'internal' && $data['_selection'] === ['method' => Items_Service_SelectionMethods::COOLING], 'Internal sizing data not restricted to its fields');
	$check(Contacts_Service_InquirySizing::isInternal($row) && !Contacts_Service_InquirySizing::isInternal(['formid' => 0, 'shopid' => 0, 'data' => '{}']) && !Contacts_Service_InquirySizing::isInternal(['formid' => 7, 'shopid' => 0, 'data' => $row['data']]), 'Internal marker accepted without its record shape');

	// The same comparison core as the inquiry with identical conditions, then the immutable stored choice.
	$sizingOpened = $internal->open($id);
	$check($sizingOpened['original_inputs'] === ['water_outlet_degC' => '10', 'ambient_degC' => '35', 'required_cooling_kW' => '35'] && array_column($sizingOpened['comparison']['candidates'], 'cooling_capacity_kW') === array_column($opened['comparison']['candidates'], 'cooling_capacity_kW'), 'Internal sizing uses a different calculation');
	$choice = $sizingOpened['comparison']['candidates'][0]['selection_sha256'];
	$stored = $internal->save($id, $choice);
	$check($stored['formid'] === 0 && $stored['shopid'] === 0 && $stored['inquiryid'] === $id && $internal->save($id, $choice) == $stored && $internal->open($id)['saved']['evidence']['selection_sha256'] === $choice, 'Internal selection not stored or not replayable');
	technicalContext(20, 200); $reject(fn() => $internal->open($id), 'Foreign tenant opened internal sizing'); technicalContext();

	// Reopening shows labelled conditions and the stored selection; the marker stays internal.
	$view = (new Contacts_Service_InquiryView())->build((new Contacts_Model_DbTable_Inquiry())->getDetail($id));
	$labels = array_column($view['fields'], 'label', 'name');
	$check(($labels['water_outlet'] ?? null) === 'CONTACT_SIZING_WATER_OUTLET' && ($labels['required_cooling'] ?? null) === 'CONTACT_SIZING_REQUIRED_COOLING' && !isset($labels['_source']) && $view['selection']['machine']['sku'] === $stored['evidence']['machine']['sku'], 'Reopened internal sizing lacks conditions or selection');

	// Other media are stored for manual sizing; water capacities are neither shown nor saved for them.
	foreach(['glycol', 'other'] as $medium) {
		$fluidId = $sizing->create(array_replace($good, ['medium' => $medium, 'message' => 'Ethylene glycol 30 %']));
		$fluidOpened = $internal->open($fluidId);
		$check($fluidOpened['fluid_review'] && !$fluidOpened['can_save'] && $fluidOpened['comparison'] === ['candidates' => [], 'rejected' => []], 'Water capacities offered for '.$medium);
		try { $internal->save($fluidId, $choice); $check(false, 'Water selection saved for '.$medium); } catch(RuntimeException $e) { $check($e->getMessage() === Contacts_Service_InquiryBergcold::FLUID_REVIEW && $e->getCode() === 409, 'Fluid review not reported'); }
		$fluidData = json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$fluidId]), true);
		$check(!isset($fluidData['_selection']['bergcold']) && $fluidData['medium'] === $medium, 'Fluid sizing stored a selection or lost its medium');
		$db->delete('shopinquirydata', ['id = ?' => $fluidId]);
	}
	$check(!$internal->open($id)['fluid_review'] && Contacts_Service_InquirySizing::inputs(['water_outlet' => '10', 'ambient' => '35', 'required_cooling' => '35']) === ['water_outlet_degC' => '10', 'ambient_degC' => '35', 'required_cooling_kW' => '35'], 'Water sizing marked for fluid review');
	// Complete water-glycol details (mass percent) calculate with the assigned planning profile; details of other media are dropped.
	foreach([['glycol_type' => 'brine', 'glycol_concentration' => '30'], ['glycol_type' => 'ethylene', 'glycol_concentration' => '0'], ['glycol_type' => 'ethylene', 'glycol_concentration' => '101'], ['glycol_type' => 'ethylene', 'glycol_concentration' => 'x']] as $bad) $reject(fn() => $sizing->create(array_replace($good, ['medium' => 'glycol'], $bad)), 'Invalid glycol details stored');
	$waterId = $sizing->create($good + ['glycol_type' => 'ethylene', 'glycol_concentration' => '30']);
	$check(!array_intersect_key(json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$waterId]), true), ['glycol_type' => 1, 'glycol_concentration' => 1]), 'Glycol details stored for water'); $db->delete('shopinquirydata', ['id = ?' => $waterId]);
	$glycolId = $sizing->create(array_replace($good, ['medium' => 'glycol', 'glycol_type' => 'ethylene', 'glycol_concentration' => '30']));
	$glycolOpened = $internal->open($glycolId);
	$check(!$glycolOpened['fluid_review'] && $glycolOpened['original_inputs']['fluid_concentration_basis'] === 'mass_fraction' && !$glycolOpened['comparison']['candidates'] && in_array('fluid_correction_profile_missing', array_merge(...array_column($glycolOpened['comparison']['rejected'], 'reasons')), true), 'Glycol sizing without profile offered water capacities');
	require_once __DIR__.'/fixtures/fluid-correction.php';
	$skus = array_column(array_column($opened['comparison']['candidates'], 'machine'), 'sku'); $refrigerant = array_values($opened['comparison']['candidates'][0]['compressors'])[0]['curve']['refrigerant'];
	$profile = fluidCorrectionFixture('fixture:glycol:sizing', $skus, [$refrigerant]);
	$imported = (new Items_Service_TechnicalDataset())->importJson(Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$profile]]))['revisions']['technicaldataset:fixture:glycol:sizing@1'];
	$glycolOpened = $internal->open($glycolId); $water = array_column($opened['comparison']['candidates'], null, 'selection_sha256');
	$check(count($glycolOpened['comparison']['candidates']) > 0 && $glycolOpened['can_save'], 'Glycol sizing with an assigned profile not calculated');
	foreach($glycolOpened['comparison']['candidates'] as $candidate) {
		$reference = $candidate['fluid_correction']['reference']['cooling_capacity_kW'];
		$check(abs($candidate['cooling_capacity_kW'] - $reference * 0.97) < 1e-9 && $candidate['compressor_cop'] === null && $candidate['fluid_correction']['profile']['dataset_key'] === 'fixture:glycol:sizing' && $candidate['fluid_correction']['level'] === 'planning', 'Internal glycol candidate not corrected once from the water reference');
	}
	$glycolChoice = $glycolOpened['comparison']['candidates'][0]['selection_sha256'];
	$glycolStored = $internal->save($glycolId, $glycolChoice);
	$check($glycolStored['evidence']['fluid_correction']['profile']['revision'] === 1 && $glycolStored['evidence']['fluid_correction']['profile']['payload_sha256'] === $imported['sha256'] && array_slice($glycolStored['evidence']['fluid_correction']['medium'], 0, 2) === ['mixture' => 'ethylene_glycol_water', 'concentration_basis' => 'mass_fraction'] && (float)$glycolStored['evidence']['fluid_correction']['medium']['concentration_percent'] === 30.0, 'Glycol evidence lacks medium or profile revision');
	// A later profile revision changes new calculations only; the stored evidence keeps the revision used.
	$next = fluidCorrectionFixture('fixture:glycol:sizing', $skus, [$refrigerant], 2); $next->supersedes = (object)['dataset_key' => 'fixture:glycol:sizing', 'revision' => 1]; $next->data->rows[2]->cooling_capacity = '0.960';
	(new Items_Service_TechnicalDataset())->importJson(Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$next]]));
	$reopened = $internal->open($glycolId); $newId = $sizing->create(array_replace($good, ['medium' => 'glycol', 'glycol_type' => 'ethylene', 'glycol_concentration' => '30'])); $fresh = $internal->open($newId)['comparison']['candidates'][0];
	$check($reopened['saved'] == $glycolStored && $reopened['comparison'] === null && $fresh['fluid_correction']['profile']['revision'] === 2 && abs($fresh['cooling_capacity_kW'] - $fresh['fluid_correction']['reference']['cooling_capacity_kW'] * 0.96) < 1e-9, 'Profile revision recalculated history or not used for new calculations');
	$db->update('technicaldataset', ['status' => 'withdrawn'], ['dataset_key = ?' => 'fixture:glycol:sizing']);
	$check(!$internal->open($newId)['comparison']['candidates'], 'Withdrawn profile still corrects'); $db->delete('shopinquirydata', ['id IN (?)' => [$glycolId, $newId]]);
	// Public inquiries: glycol details or a non-water medium block the comparison just like the public form.
	$public = $db->fetchRow('SELECT formid, shopid, clientid, data FROM shopinquirydata WHERE id = ?', [(int)$opened['inquiry']['id']]);
	foreach([['glykol_anteil' => '30'], ['medium' => 'Wasser/Glykol'], ['medium' => 'Sole'], ['medium' => '']] as $extra) {
		$publicData = array_diff_key(json_decode($public['data'], true), ['_selection' => true]) + ['_selection' => ['method' => Items_Service_SelectionMethods::COOLING]];
		$db->insert('shopinquirydata', ['formid' => $public['formid'], 'shopid' => $public['shopid'], 'clientid' => $public['clientid'], 'token' => bin2hex(random_bytes(32)), 'data' => json_encode($publicData + $extra), 'status' => 'new']);
		$publicId = (int)$db->lastInsertId();
		$publicOpened = $internal->open($publicId);
		$check($publicOpened['fluid_review'] && !$publicOpened['comparison']['candidates'] && !$publicOpened['can_save'], 'Public fluid inquiry offered water capacities');
		$db->delete('shopinquirydata', ['id = ?' => $publicId]);
	}
	$publicData = array_diff_key(json_decode($public['data'], true), ['_selection' => true]) + ['_selection' => ['method' => Items_Service_SelectionMethods::COOLING], 'medium' => 'Wasser'];
	$db->insert('shopinquirydata', ['formid' => $public['formid'], 'shopid' => $public['shopid'], 'clientid' => $public['clientid'], 'token' => bin2hex(random_bytes(32)), 'data' => json_encode($publicData), 'status' => 'new']);
	$publicId = (int)$db->lastInsertId(); $check(count($internal->open($publicId)['comparison']['candidates']) === count($opened['comparison']['candidates']), 'Explicit water inquiry blocked'); $db->delete('shopinquirydata', ['id = ?' => $publicId]);

	// A regular quote draft follows the existing inquiry workflow.
	if(!$db->fetchOne('SELECT id FROM currency WHERE clientid = 100 AND code = ?', ['EUR'])) $db->insert('currency', ['code' => 'EUR', 'name' => 'Synthetic Euro', 'symbol' => 'EUR', 'clientid' => 100, 'ordering' => 0]);
	if(!$db->fetchOne('SELECT id FROM language WHERE clientid = 100')) $db->insert('language', ['code' => 'de_DE', 'name' => 'Synthetic German', 'clientid' => 100, 'ordering' => 0]);
	if(!$db->fetchOne('SELECT id FROM template WHERE clientid = 100')) $db->insert('template', ['clientid' => 100, 'activated' => 1, 'default' => 1]);
	Zend_Controller_Action_HelperBroker::addPath(dirname(__DIR__, 2).'/application/controllers/helpers', 'Application_Controller_Action_Helper');
	Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE')); Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'de_DE'));
	$translator = new DEEC_Translate('de_DE'); $translator->loadModule('contacts'); Zend_Registry::set('DEEC_Translate', $translator);
	$quotes = (int)$db->fetchOne('SELECT COUNT(*) FROM quote');
	$draft = (new Contacts_Service_InquiryWorkflow())->createQuoteDraft($id);
	$quote = $db->fetchRow('SELECT * FROM quote WHERE id = ?', [$draft['id']]); $positions = $db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? AND deleted = 0', [$draft['id']]);
	$check($draft['created'] && (int)$quote['contactid'] === 9800 && $quote['reference'] === 'Synthetic project' && count($positions) === 1 && $positions[0]['sku'] === $stored['evidence']['machine']['sku'] && str_contains($positions[0]['description'], 'Kältebedarf: 35 kW'), 'Internal sizing did not create a regular quote draft');
	$check((new Contacts_Service_InquiryWorkflow())->createQuoteDraft($id) === ['id' => $draft['id'], 'created' => false] && (int)$db->fetchOne('SELECT COUNT(*) FROM quote') === $quotes + 1, 'Repeated quote creation duplicated the internal sizing quote');
	$reject(fn() => $internal->save($id, $choice === $sizingOpened['comparison']['candidates'][1]['selection_sha256'] ? $choice : $sizingOpened['comparison']['candidates'][1]['selection_sha256']), 'Quoted internal sizing changed');

	$db->delete('quotepos', ['parentid = ?' => $draft['id']]); $db->delete('quote', ['id = ?' => $draft['id']]);
	$db->delete('shopinquirydata', ['id = ?' => $id]); $db->delete('contact', ['id IN (?)' => [$contactId, $foreignContact]]);
	echo "PASS: internal sizing without inquiry (validation, customer scope, rollout, rights, same calculation, fluid review, immutable choice, tenant, reopen and regular quote draft)\n";
})();
