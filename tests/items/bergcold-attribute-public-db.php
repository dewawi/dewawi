<?php

// Reuse the 45 synthetic attribute machines; never read installation data.
(function() use ($db, $engine, $service, $work, $items, $assignments, $article, $check, $reject, $input) {
	$db->insert('client', ['id' => 400, 'company' => 'Synthetic public attribute owner']);
	$db->insert('user', ['id' => 40, 'clientid' => 400, 'password' => '', 'activated' => 1]);
	$db->insert('permission', ['userid' => 40, 'clientid' => 400, 'items' => json_encode(['item' => ['view','edit'], 'technicaldataset' => ['view','import']])]);
	technicalContext(40, 400);
	$article = function($sku, $model) use ($db) { $db->insert('item', ['clientid' => 400, 'sku' => $sku, 'manufacturersku' => $model, 'title' => 'Synthetic public '.$sku]); return (int)$db->lastInsertId(); };
	$items = []; foreach($assignments as $sku => $values) $items[$sku] = $article($sku, 'OEM-'.$sku);
	$record = bergcoldPolynomial('fixture:public-attributes', '13', '3'); $record->data->model = 'PUB-ATTR-OEM';
	$compressor = $article('PUB-ATTR-COMP', 'PUB-ATTR-OEM'); $archive = bergcoldAttributeArchive($compressor, $record);
	$publicAssignments = $assignments; $extra = false;
	foreach($publicAssignments as &$values) { $values[0] = 'PUB-ATTR-COMP'; if(!$extra && $values[1] === 4) { $values[1] = 8; $extra = true; } } unset($values);
	bergcoldImportAttributes($publicAssignments);
	$prepared = $engine->preparePublication(); $catalog = $prepared['catalog'];
	$check(count($catalog->machines) === 45 && array_sum(array_map(fn($m) => count($m->compressors), $catalog->machines)) === 129 && !$prepared['rejected'], '45-model/129-instance preparation failed');
	$check(count($engine->compare($input)['candidates']) === 45, 'Public preparation changed internal availability');
	// The database goes back to the 1.3.0 schema of attributes and groups and through the update that adds key, data type
	// and visibility (PD-02 P1) again: a published snapshot holds exactly the columns of itematr and itematrset in the
	// structure of release 1.3.0, as one made on 1.3.0 does, never a later column such as a unit, reference condition,
	// source or check, and stays valid when columns are added.
	$db->query('ALTER TABLE itematr DROP INDEX itematr_active_identity, DROP COLUMN activekey, DROP COLUMN visibility, DROP COLUMN datatype, DROP COLUMN instancekey, DROP COLUMN attrkey');
	$db->query('ALTER TABLE itematrset DROP COLUMN visibility');
	$snapshot = array_values((array)$prepared['snapshots'])[0];
	$attributeColumns = array_keys((array)$snapshot['attributes'][0]); $groupColumns = array_keys((array)array_values((array)$snapshot['groups'])[0]);
	$check($attributeColumns === ['id', 'parentid', 'itemid', 'masterid', 'atrsetid', 'sku', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku', 'ordering', 'clientid', 'created', 'createdby', 'modified', 'modifiedby', 'deleted']
		&& $groupColumns === ['id', 'parentid', 'title', 'image', 'description', 'ordering', 'clientid', 'created', 'createdby', 'modified', 'modifiedby', 'locked', 'lockedtime', 'deleted'], 'A published snapshot holds other than the 1.3.0 columns');
	$check(!array_intersect(['conditionid', 'origin', 'reviewed', 'reviewedby', 'reviewhash', 'sourceclientid', 'sourcedatasetid', 'sourcepage', 'sourceversionid', 'unitcode'], $attributeColumns), 'A published snapshot holds a column of 1.3.1');
	$path = $work.'/attribute-public-catalogs'; mkdir($path); $directoryBefore = getenv('DEWAWI_BERGCOLD_CATALOG_DIR'); $publicationBefore = getenv('DEWAWI_BERGCOLD_PUBLICATION_DIR');
	putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$path); putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR='.$path);
	$catalogPath = $path.'/400-'.hash('sha256', $catalog->catalog_key).'-r1.json'; file_put_contents($catalogPath, Items_Service_BergcoldSelection::encode($prepared));
	$db->insert('shop', ['clientid' => 400, 'title' => 'Synthetic attribute publication', 'activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1]); $site = (int)$db->lastInsertId();
	$db->insert('category', ['clientid' => 400, 'shopid' => $site, 'type' => 'shop', 'activated' => 1, 'title' => 'Synthetic machines']); $category = (int)$db->lastInsertId();
	$entries = [];
	foreach($catalog->machines as $m) {
		$id = $items[$m->sku]; $db->update('item', ['shopid' => $site, 'shopcatid' => $category, 'shopenabled' => 1], ['id = ?' => $id]);
		$entries[] = (object)['sku' => $m->sku, 'manufacturersku' => $m->manufacturersku, 'stage_key' => $m->stage_key, 'itemid' => $id, 'output_fields' => Shops_Service_BergcoldPublication::REQUIRED_FIELDS];
	}
	require_once __DIR__.'/fixtures/bergcold-public.php'; require_once __DIR__.'/fixtures/bergcold-selection.php';
	$manifest = bergcoldPublicManifest($catalog, $site, $entries); $manifest->format_version = 2; $manifest->rights->source_sha256s = $prepared['required_source_sha256s'];
	foreach(Shops_Service_BergcoldPublication::DEFAULT_TEMPERATURE_RANGES as $field => [$min, $max]) $manifest->input_ranges->$field = (object)['min' => (string)$min, 'max' => (string)$max];
	$manifestPath = $path.'/400-'.$site.'-'.hash('sha256', $manifest->publication_key).'.json';
	$write = fn($data) => file_put_contents($manifestPath, Items_Service_TechnicalJson::encode($data), LOCK_EX); $write($manifest);
	$form = bergcoldSelectionForm($catalog); $form['_settings']['selection']['publication_key'] = $manifest->publication_key; $settings = $form['_settings']['selection'];
	$db->insert('shopinquiryform', ['clientid' => 400, 'shopid' => $site, 'title' => 'Synthetic attribute form', 'fields' => json_encode($form)]); $formRow = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ?', [(int)$db->lastInsertId()]);
	$scope = function($owner = 400, $siteId = null) use ($site) { Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => $siteId ?? $site, 'clientid' => $owner], [], ['catalog','inquiry'])); Zend_Auth::getInstance()->clearIdentity(); };
	// The update that adds key, data type and visibility runs before the first public selection, as on an installation.
	$migration = glob(dirname(__DIR__, 2).'/install/config/migrations/1.3.0-1.3.1/*-attribute-identity.sql');
	$check(count($migration) === 1, 'The attribute identity migration is missing');
	foreach(array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', file_get_contents($migration[0]))))) as $statement) $db->query($statement);
	$scope(); $adapter = new Shops_Service_Bergcold(); $request = array_replace($input, ['required_cooling_kW' => '100']);
	$reject(fn() => $engine->preparePublication(), 'Public snapshot preparation access');
	$start = hrtime(true); $result = $adapter->compare($settings, $request);
	$adequate = array_filter($publicAssignments, fn($v) => $v[1] === 8); $skus = array_keys($adequate); sort($skus, SORT_STRING);
	$check(count($result['candidates']) === 3 && array_column(array_column($result['candidates'], 'machine'), 'sku') === array_slice($skus, 0, 3) && array_column($result['candidates'], 'cooling_capacity_kW') === [108.0,108.0,108.0], '100 kW ranking or deterministic same-family ties of a 1.3.0 publication after the attribute identity update');
	$check(array_column($result['candidates'], 'compressor_count') === [8, 8, 8], 'Attribute compressor count without any visibility level not shown');
	$check((hrtime(true) - $start) / 1e9 < 5 && !$result['eligible'], '45-model public execution budget/release');
	$encoded = json_encode($result);
	foreach(['attribute_snapshot','dataset_key','sha256','PUB-ATTR-COMP','Maschinenaufbau','file_ref','rights','approval'] as $private) $check(!str_contains($encoded, $private), 'Attribute-public leak '.$private);
	$originalCatalog = file_get_contents($catalogPath); $tampered = json_decode($originalCatalog);
	$firstSku = $entries[0]->sku; $tampered->snapshots->$firstSku->attributes[0]->description = 'changed';
	file_put_contents($catalogPath, Items_Service_BergcoldSelection::encode((array)$tampered)); $reject(fn() => $adapter->compare($settings, $request), 'Tampered attribute snapshot accepted'); file_put_contents($catalogPath, $originalCatalog);
	$tampered = json_decode($originalCatalog); $tampered->catalog->machines[0]->compressors[0]->polynomial->sha256 = str_repeat('0', 64);
	file_put_contents($catalogPath, Items_Service_BergcoldSelection::encode((array)$tampered)); $reject(fn() => $adapter->compare($settings, $request), 'Tampered generated polynomial reference accepted'); file_put_contents($catalogPath, $originalCatalog);
	$values = ['water' => '10', 'ambient' => '35', 'load' => '100', 'bergcold_choice' => $result['candidates'][0]['choice']];
	$token = bin2hex(random_bytes(16)); $saved = $adapter->submit($formRow, $values, $values, $token); $stored = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$saved['id']]); $proof = json_decode($stored, true)['_selection']['bergcold_public']['evidence'];
	$check(isset($proof['attribute_snapshot']['sha256']) && $proof['public_ranking']['policy'] === Shops_Service_Bergcold::RECOMMENDATION_POLICY && $proof['cooling_capacity_kW'] == 108 && strlen($stored) < 65535, 'Historical attribute/top-three evidence or storage budget');
	$check($proof['compressors']['compressor1']['package']['status'] === 'draft' && !$proof['eligible'], 'Draft curve silently approved');
	// PD-02 P1: a count whose attribute the website does not show is left out of the selection and the customer summary;
	// ranking, calculation and evidence keep it, and the internal summary shows it. Without any level the counts stay shown.
	$counts = fn(array $selection): array => array_map(fn($c) => array_intersect_key($c, array_flip(['compressor_count', 'circuit_count'])), $selection['candidates']);
	$labels = function(int $id, bool $internal) use ($db, $form): array {
		$row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?', [$id]);
		$summary = (new Shops_Service_InquirySummary('de_DE', fn(string $key, array $args = []): string => $key))->build($form, json_decode($row['data'], true), $row, $internal);
		return array_column(array_column($summary['sections'], null, 'key')['selected']['rows'] ?? [], 'label');
	};
	$check(in_array('INQUIRY_SUMMARY_COMPRESSORS', $labels($saved['id'], false), true), 'Customer summary lost the shown compressor count');
	$withCircuits = clone $manifest; $withCircuits->machines = array_map(fn($e) => (object)(['output_fields' => array_merge(Shops_Service_BergcoldPublication::REQUIRED_FIELDS, ['circuit_count'])] + (array)$e), $entries); $write($withCircuits);
	$shown = $adapter->compare($settings, $request);
	$check(array_column($shown['candidates'], 'compressor_count') === [8, 8, 8] && count(array_column($shown['candidates'], 'circuit_count')) === 3, 'Counts of attributes without a level not shown');
	$db->update('itematr', ['visibility' => 'internal'], ['clientid = ?' => 400, 'title = ?' => 'Verdichteranzahl']);
	$hiddenCount = $adapter->compare($settings, $request);
	$check(array_column(array_column($hiddenCount['candidates'], 'machine'), 'sku') === array_column(array_column($shown['candidates'], 'machine'), 'sku') && array_column($hiddenCount['candidates'], 'cooling_capacity_kW') === [108.0, 108.0, 108.0]
		&& !array_column($hiddenCount['candidates'], 'compressor_count') && count(array_column($hiddenCount['candidates'], 'circuit_count')) === 3, 'An internal compressor count attribute was shown or changed the ranking: '.json_encode($counts($hiddenCount)));
	$hiddenValues = array_replace($values, ['bergcold_choice' => $hiddenCount['candidates'][0]['choice']]); $hiddenSaved = $adapter->submit($formRow, $hiddenValues, $hiddenValues, bin2hex(random_bytes(16)));
	$hiddenProof = json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$hiddenSaved['id']]), true)['_selection']['bergcold_public']['evidence'];
	$check($hiddenProof['compressor_count'] === 8 && count($hiddenProof['compressors']) === 8, 'The evidence lost the count of a hidden attribute');
	$check(!in_array('INQUIRY_SUMMARY_COMPRESSORS', $labels($hiddenSaved['id'], false), true) && in_array('INQUIRY_SUMMARY_CIRCUITS', $labels($hiddenSaved['id'], false), true) && in_array('INQUIRY_SUMMARY_COMPRESSORS', $labels($hiddenSaved['id'], true), true),
		'Customer summary showed a hidden count, or the internal summary lost it');
	$check(!in_array('INQUIRY_SUMMARY_COMPRESSORS', $labels($saved['id'], false), true) && in_array('INQUIRY_SUMMARY_COMPRESSORS', $labels($saved['id'], true), true), 'An earlier inquiry still shows the now hidden count to the customer');
	// The level of the group applies as well: a group for customer documents hides both counts from the website.
	$db->update('itematr', ['visibility' => null], ['clientid = ?' => 400, 'title = ?' => 'Verdichteranzahl']);
	$db->update('itematrset', ['visibility' => 'documents'], ['clientid = ?' => 400, 'title = ?' => 'Technische Daten']);
	$hiddenGroup = $adapter->compare($settings, $request);
	$check(count($hiddenGroup['candidates']) === 3 && $counts($hiddenGroup) === [[], [], []], 'Counts of a group for documents shown on the website: '.json_encode($counts($hiddenGroup)));
	$db->update('itematrset', ['visibility' => 'public'], ['clientid = ?' => 400, 'title = ?' => 'Technische Daten']);
	$check($counts($adapter->compare($settings, $request)) === $counts($shown), 'Public counts not shown again');
	$db->update('itematrset', ['visibility' => null], ['clientid = ?' => 400, 'title = ?' => 'Technische Daten']); $write($manifest);
	// A renamed count attribute is found by its key: its own level decides, not its new title; a title without the key
	// still counts as before.
	$countRow = $db->fetchRow('SELECT id, itemid, attrkey, visibility FROM itematr WHERE clientid = 400 AND parentid = itemid AND deleted = 0 AND title = ? ORDER BY id LIMIT 1', ['Verdichteranzahl']);
	$db->update('itematr', ['title' => 'Anzahl der Verdichter', 'attrkey' => 'verdichteranzahl', 'visibility' => 'internal'], ['id = ?' => $countRow['id']]);
	$check(in_array('compressor_count', Shops_Service_Bergcold::hiddenCounts(400, (int)$countRow['itemid']), true), 'An internal count attribute renamed under its key was shown');
	$db->update('itematr', ['visibility' => null], ['id = ?' => $countRow['id']]);
	$check(!in_array('compressor_count', Shops_Service_Bergcold::hiddenCounts(400, (int)$countRow['itemid']), true), 'A shown count attribute renamed under its key was hidden');
	$db->update('itematr', ['title' => 'Verdichteranzahl', 'attrkey' => null, 'visibility' => 'internal'], ['id = ?' => $countRow['id']]);
	$check(in_array('compressor_count', Shops_Service_Bergcold::hiddenCounts(400, (int)$countRow['itemid']), true), 'An internal count attribute without key was shown');
	$db->update('itematr', ['attrkey' => $countRow['attrkey'], 'visibility' => $countRow['visibility']], ['id = ?' => $countRow['id']]);
	foreach([1, 2] as $available) {
		$limited = clone $manifest; $limited->machines = array_values(array_filter($entries, fn($e) => in_array($e->sku, array_slice($skus, 0, $available), true))); $write($limited);
		$check(count($adapter->compare($settings, $request)['candidates']) === $available, 'Sparse publication padded recommendations');
	} $write($manifest);
	$check(!$adapter->compare($settings, array_replace($request, ['required_cooling_kW' => '200']))['candidates'], 'Undersized recommendations padded empty result');
	$check(!$adapter->compare($settings, array_replace($request, ['water_outlet_degC' => '25']))['candidates'], 'Out-of-envelope machines recommended');
	foreach([['description' => 'other'], ['description' => 'bergcold', 'value' => 'changed']] as $delta) {
		$marker = $db->fetchRow("SELECT * FROM itematr WHERE clientid = 400 AND parentid = ? AND title = 'Auslegungsverfahren' AND deleted = 0", [$entries[0]->itemid]);
		$db->update('itematr', $delta, ['id = ?' => $marker['id']]); $reject(fn() => $adapter->compare($settings, $request), 'Stale attribute snapshot');
		$check(!$adapter->submit($formRow, $values, $values, $token)['inserted'] && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$saved['id']]) === $stored, 'Attribute change altered historical replay');
		$db->update('itematr', array_intersect_key($marker, $delta), ['id = ?' => $marker['id']]);
	}
	$inquiriesBefore = $db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	$reject(fn() => $service->withPublishedBergcold($settings, $request, function($publication) use ($db, $marker, $site, $formRow) {
		$db->insert('shopinquirydata', ['clientid' => 400, 'shopid' => $site, 'formid' => $formRow['id'], 'token' => bin2hex(random_bytes(16)), 'data' => '{}']);
		$db->update('itematr', ['description' => 'other'], ['id = ?' => $marker['id']]); return [];
	}), 'In-flight attribute mutation committed');
	$check($db->fetchOne('SELECT COUNT(*) FROM shopinquirydata') === $inquiriesBefore && $db->fetchRow('SELECT * FROM itematr WHERE id = ?', [$marker['id']]) === $marker, 'Attribute revalidation failed to roll back consumer writes');
	$bad = clone $manifest; $bad->rights = clone $manifest->rights; $bad->rights->source_sha256s = [$catalog->source->sha256]; $write($bad);
	$reject(fn() => $adapter->compare($settings, $request), 'Derived archive source rights missing'); $write($manifest);
	$bad = clone $manifest; $bad->revision = 2; $write($bad); $kept = $adapter->compare($settings, $request, $values['bergcold_choice']); $check(!$kept['invalid'] && $kept['selected'] !== null, 'Unchanged re-publication invalidated the visitor choice'); $write($manifest);
	$bad = clone $manifest; $bad->status = 'revoked'; $write($bad); $reject(fn() => $adapter->submit($formRow, $values, $values, bin2hex(random_bytes(16))), 'Revoked derived publication'); $write($manifest);
	// Hiding the chosen machine refuses its submission; the choice of another, unchanged machine stays valid.
	$hiddenSku = $result['candidates'][0]['machine']['sku']; $hidden = $items[$hiddenSku]; $db->update('item', ['shopenabled' => 0], ['id = ?' => $hidden]);
	$changed = $adapter->compare($settings, $request, $result['candidates'][1]['choice']);
	$check(count($changed['candidates']) === 3 && !$changed['invalid'] && $changed['selected']['machine']['sku'] === $result['candidates'][1]['machine']['sku'] && !in_array($hiddenSku, array_column(array_column($changed['candidates'], 'machine'), 'sku'), true), 'Hidden candidate offered or unaffected choice discarded');
	$check($adapter->compare($settings, $request, $values['bergcold_choice'])['invalid'], 'Hidden candidate choice accepted');
	$reject(fn() => $adapter->submit($formRow, $values, $values, bin2hex(random_bytes(16))), 'Hidden candidate final submission'); $db->update('item', ['shopenabled' => 1], ['id = ?' => $hidden]);
	$curveId = (int)$db->fetchOne('SELECT id FROM technicaldataset WHERE clientid = 400 AND dataset_key = ? AND revision = ?', [$archive['record']->dataset_key, $archive['reference']->revision]);
	$db->update('technicaldataset', ['status' => 'withdrawn'], ['id = ?' => $curveId]); $check(!$adapter->compare($settings, $request)['candidates'], 'Withdrawn curve recommended'); $db->update('technicaldataset', ['status' => 'draft'], ['id = ?' => $curveId]);
	$scope(200); $reject(fn() => $adapter->compare($settings, $request), 'Derived cross-tenant publication'); $scope(400, $site + 100000); $reject(fn() => $adapter->compare($settings, $request), 'Derived cross-site publication');
	technicalContext(40, 400);
	$next = bergcoldAttributeArchive($compressor, $record); $scope(); $reject(fn() => $adapter->compare($settings, $request), 'Explicit active revision change');
	technicalContext(40, 400); (new Items_Service_TechnicalFiles())->activate($archive['reference']);
	$record->data->operating_envelope = null; $missing = bergcoldAttributeArchive($compressor, $record); $preparedMissing = $engine->preparePublication();
	$check(count(array_filter($preparedMissing['rejected'], fn($r) => in_array('operating_envelope_missing', $r['reasons'], true))) === 45, 'Missing public envelope blocker not reported internally');
	(new Items_Service_TechnicalFiles())->activate($archive['reference']);
	$scope(); $reject(fn() => $service->withPublishedBergcold($settings, $request, function($publication) use ($record) { $publication->authorizeRecord($record); return []; }), 'Missing public envelope accepted');
	$secondEntry = $entries[array_search(end($skus), array_column($entries, 'sku'), true)];
	$db->insert('shop', ['clientid' => 400, 'title' => 'Second synthetic attribute site', 'activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1]); $siteB = (int)$db->lastInsertId();
	$db->insert('category', ['clientid' => 400, 'shopid' => $siteB, 'type' => 'shop', 'activated' => 1, 'title' => 'Other synthetic site']); $categoryB = (int)$db->lastInsertId();
	$db->update('item', ['shopid' => $siteB, 'shopcatid' => $categoryB], ['id = ?' => $secondEntry->itemid]);
	$manifestB = bergcoldPublicManifest($catalog, $siteB, [$secondEntry]); $manifestB->format_version = 2; $manifestB->rights->source_sha256s = $prepared['required_source_sha256s'];
	$manifestB->input_ranges = $manifest->input_ranges;
	$pathB = $path.'/400-'.$siteB.'-'.hash('sha256', $manifestB->publication_key).'.json'; file_put_contents($pathB, Items_Service_TechnicalJson::encode($manifestB));
	$db->insert('shopinquiryform', ['clientid' => 400, 'shopid' => $siteB, 'title' => 'Second synthetic form', 'fields' => json_encode($form)]); $formB = (int)$db->lastInsertId();
	file_put_contents($work.'/bergcold-attribute-public.json', json_encode(['siteA' => $site, 'siteB' => $siteB, 'formid' => (int)$formRow['id'], 'formB' => $formB, 'publication_dir' => $path, 'catalog_dir' => $path, 'paths' => [$site => $manifestPath, $siteB => $pathB], 'required_kW' => '100', 'capacity_kW' => 108, 'expected_sku' => $skus[0], 'other_sku' => $secondEntry->sku, 'capacities' => ['108,00'], 'cop' => '3,86', 'changed_load' => '101']));
	technicalContext(30, 300);
	putenv($directoryBefore === false ? 'DEWAWI_BERGCOLD_CATALOG_DIR' : 'DEWAWI_BERGCOLD_CATALOG_DIR='.$directoryBefore); putenv($publicationBefore === false ? 'DEWAWI_BERGCOLD_PUBLICATION_DIR' : 'DEWAWI_BERGCOLD_PUBLICATION_DIR='.$publicationBefore);
})();
