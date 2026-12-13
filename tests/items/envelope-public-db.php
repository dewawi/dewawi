<?php

require_once __DIR__.'/fixtures/bergcold-public.php'; require_once __DIR__.'/fixtures/bergcold-selection.php';
$prepared = $attributes->preparePublication(); $catalog = $prepared['catalog'];
$check(!$prepared['rejected'] && count($catalog->machines) === 45 && array_sum(array_map(fn($m) => count($m->compressors), $catalog->machines)) === 129, 'New snapshot lost envelopes or 129 instances');
$path = $work.'/envelope-public-catalogs'; mkdir($path); $catalogBefore = getenv('DEWAWI_BERGCOLD_CATALOG_DIR'); $publicationBefore = getenv('DEWAWI_BERGCOLD_PUBLICATION_DIR');
putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$path); putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR='.$path);
$catalogPath = $path.'/500-'.hash('sha256', $catalog->catalog_key).'-r1.json';
$db->insert('shop', ['clientid' => 500, 'title' => 'Synthetic envelope site', 'activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1]); $site = (int)$db->lastInsertId();
$db->insert('category', ['clientid' => 500, 'shopid' => $site, 'type' => 'shop', 'activated' => 1, 'title' => 'Synthetic envelopes']); $category = (int)$db->lastInsertId();
$entries = [];
foreach($catalog->machines as $machine) {
	$id = $machines[$machine->sku]; $db->update('item', ['shopid' => $site, 'shopcatid' => $category, 'shopenabled' => 1], ['id = ?' => $id]);
	$entries[] = (object)['sku' => $machine->sku, 'manufacturersku' => $machine->manufacturersku, 'stage_key' => $machine->stage_key, 'itemid' => $id, 'output_fields' => Shops_Service_BergcoldPublication::REQUIRED_FIELDS];
}
$manifest = bergcoldPublicManifest($catalog, $site, $entries); $manifest->format_version = 2; $manifest->rights->source_sha256s = $prepared['required_source_sha256s'];
foreach(Shops_Service_BergcoldPublication::DEFAULT_TEMPERATURE_RANGES as $field => [$min, $max]) $manifest->input_ranges->$field = (object)['min' => (string)$min, 'max' => (string)$max];
$manifestPath = $path.'/500-'.$site.'-'.hash('sha256', $manifest->publication_key).'.json';
$write = fn($data) => file_put_contents($manifestPath, Items_Service_TechnicalJson::encode($data), LOCK_EX);
$form = bergcoldSelectionForm($catalog); $form['_settings']['selection']['publication_key'] = $manifest->publication_key;
foreach(['water' => [-10,25], 'ambient' => [-20,45]] as $field => [$min,$max]) foreach($form['requirements'] as &$definition) if($definition['name'] === $field) $definition['attribs'] += ['min' => $min, 'max' => $max]; unset($definition);
$db->insert('shopinquiryform', ['clientid' => 500, 'shopid' => $site, 'title' => 'Synthetic envelope form', 'fields' => json_encode($form)]); $formRow = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ?', [(int)$db->lastInsertId()]);
$scope = function($owner = 500, $siteId = null) use ($site) { Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => $siteId ?? $site, 'clientid' => $owner], [], ['catalog','inquiry'])); Zend_Auth::getInstance()->clearIdentity(); };
$settings = $form['_settings']['selection']; $adapter = new Shops_Service_Bergcold();
// The old snapshot had proven envelopes; only its explicitly active revision has changed.
file_put_contents($catalogPath, Items_Service_BergcoldSelection::encode($enrichedPrepared));
$oldManifest = bergcoldPublicManifest($enrichedPrepared['catalog'], $site, $entries); $oldManifest->format_version = 2; $oldManifest->rights->source_sha256s = $enrichedPrepared['required_source_sha256s']; $oldManifest->input_ranges = $manifest->input_ranges; $write($oldManifest);
$oldSettings = $settings; $oldSettings['catalog_sha256'] = $oldManifest->catalog->sha256; $scope();
$reject(fn() => $adapter->compare($oldSettings, $input), 'Old r2 publication survived active r4 change');
file_put_contents($catalogPath, Items_Service_BergcoldSelection::encode($prepared)); $write($manifest);
$started = hrtime(true); $public = $adapter->compare($settings, $input); $elapsed = (hrtime(true) - $started) / 1e9;
$check(count($public['candidates']) === 3 && !$public['invalid'] && !$public['eligible'] && $elapsed < 5, 'A: 100kW / 10C / 35C top three or five-second budget');
foreach($public['candidates'] as $candidate) $check($candidate['cooling_capacity_kW'] >= 100 && in_array('preliminary', $candidate['warnings'], true), 'Undersized recommendation or machine release');
$check(!$adapter->compare($settings, array_replace($input, ['water_outlet_degC' => '-10', 'ambient_degC' => '45']))['candidates'], 'B: -15/60 outside polygons recommended');
$highWater = $adapter->compare($settings, array_replace($input, ['water_outlet_degC' => '25']));
$check(count($highWater['candidates']) === 3, 'C: 20/50 valid DCJ/DSH candidates missing');
foreach($highWater['candidates'] as $candidate) $check($assignments[$candidate['machine']['sku']][0] !== 'ENV-HRH029U4', 'C: HRH outside polygon recommended');
$cold = array_replace($input, ['ambient_degC' => '-20']); $empty = $adapter->compare($settings, $cold);
$check(!$empty['candidates'] && !$empty['invalid'] && (float)$empty['inputs']['ambient_degC'] === -20.0, 'D: low ambient clamped or rejected customer input');
$selection = (new Shops_Service_InquirySelection())->evaluate($form, ['selection' => $settings], ['water' => '10','ambient' => '-20','load' => '100'], []);
$check(!$selection['invalid'] && !$selection['candidates'] && !$selection['eligible'], 'Low ambient prevents manual inquiry');
$reject(fn() => Items_Service_BergcoldSelection::inputs($cold), 'Private invalid compressor point accepted');
foreach([['water_outlet_degC' => '-10.1'], ['water_outlet_degC' => '25.1'], ['ambient_degC' => '-20.1'], ['ambient_degC' => '45.1'], ['required_cooling_kW' => '1001']] as $bad) $reject(fn() => $adapter->compare($settings, array_replace($input, $bad)), 'Customer range exceeded');
$values = ['water' => '10','ambient' => '35','load' => '100','bergcold_choice' => $public['candidates'][0]['choice']]; $token = bin2hex(random_bytes(16));
$saved = $adapter->submit($formRow, $values, $values, $token); $evidenceBytes = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$saved['id']]); $proof = json_decode($evidenceBytes, true)['_selection']['bergcold_public']['evidence'];
$check($proof['attribute_snapshot']['compressor']['archive']['revision'] === 4 && !$proof['eligible'] && $proof['compressors']['compressor1']['operating_region']['status'] === 'inside', 'Derived archive identity / polygon evidence lost on inquiry');
foreach($mapper->definitions()->sources as $document) {
	$bad = clone $manifest; $bad->rights = clone $manifest->rights; $bad->rights->source_sha256s = array_values(array_diff($bad->rights->source_sha256s, [$document->sha256])); $write($bad);
	$reject(fn() => $adapter->compare($settings, $input), 'Missing OEM PDF public-use rights accepted');
} $write($manifest);
$bad = clone $manifest; $bad->input_ranges = clone $manifest->input_ranges; $bad->input_ranges->water_outlet_degC = (object)['min' => '-20', 'max' => '35']; $write($bad);
$check(count($adapter->compare($settings, $input)['candidates']) === 3, 'Operator-defined wider temperature range rejected'); $write($manifest);
foreach([['min' => '30','max' => '10'], ['min' => '-273.15','max' => '10'], ['min' => 'NaN','max' => '10']] as $invalidRange) {
 $bad = clone $manifest; $bad->input_ranges = clone $manifest->input_ranges; $bad->input_ranges->water_outlet_degC = (object)$invalidRange; $write($bad);
 $reject(fn() => $adapter->compare($settings, $input), 'Invalid configured range accepted');
} $write($manifest);
$bad = clone $manifest; $bad->revision = 2; $write($bad); $kept = $adapter->compare($settings, $input, $values['bergcold_choice']);
$check(!$kept['invalid'] && $kept['selected']['machine']['sku'] === $public['candidates'][0]['machine']['sku'], 'Unchanged re-publication invalidated the visitor choice');
$check($adapter->compare($settings, array_replace($input, ['ambient_degC' => '34']), $values['bergcold_choice'])['invalid'], 'Choice survived changed operating conditions');
$bad->status = 'revoked'; $write($bad); $reject(fn() => $adapter->submit($formRow, $values, $values, bin2hex(random_bytes(16))), 'Revoked derived publication accepted');
$check(!$adapter->submit($formRow, $values, $values, $token)['inserted'] && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$saved['id']]) === $evidenceBytes, 'Historical inquiry replay changed'); $write($manifest);
$scope(200); $reject(fn() => $adapter->compare($settings, $input), 'Foreign site owner'); $scope(500, $site + 100000); $reject(fn() => $adapter->compare($settings, $input), 'Foreign website'); $scope();
$other = end($entries); $db->insert('shop', ['clientid' => 500, 'title' => 'Second synthetic envelope site', 'activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1]); $siteB = (int)$db->lastInsertId();
$db->insert('category', ['clientid' => 500, 'shopid' => $siteB, 'type' => 'shop', 'activated' => 1, 'title' => 'Other synthetic envelopes']); $categoryB = (int)$db->lastInsertId();
$db->update('item', ['shopid' => $siteB, 'shopcatid' => $categoryB], ['id = ?' => $other->itemid]);
$manifestB = bergcoldPublicManifest($catalog, $siteB, [$other]); $manifestB->format_version = 2; $manifestB->rights->source_sha256s = $prepared['required_source_sha256s']; $manifestB->input_ranges = $manifest->input_ranges;
$pathB = $path.'/500-'.$siteB.'-'.hash('sha256', $manifestB->publication_key).'.json'; file_put_contents($pathB, Items_Service_TechnicalJson::encode($manifestB));
$db->insert('shopinquiryform', ['clientid' => 500, 'shopid' => $siteB, 'title' => 'Second envelope form', 'fields' => json_encode($form)]); $formB = (int)$db->lastInsertId();
$first = $public['candidates'][0];
file_put_contents($work.'/bergcold-envelope-public.json', json_encode(['siteA' => $site, 'siteB' => $siteB, 'formid' => (int)$formRow['id'], 'formB' => $formB, 'publication_dir' => $path, 'catalog_dir' => $path, 'paths' => [$site => $manifestPath, $siteB => $pathB], 'required_kW' => '100', 'capacity_kW' => $first['cooling_capacity_kW'], 'expected_sku' => $first['machine']['sku'], 'other_sku' => $other->sku, 'capacities' => [number_format($first['cooling_capacity_kW'], 2, ',', '.')], 'cop' => number_format($first['compressor_cop'], 2, ',', '.'), 'changed_load' => '101']));
echo 'PASS: derived public v2, A/B/C/D points, 45 machines / 129 instances, stale revision snapshot, independent PDF rights, exact inquiry evidence; A took '.round($elapsed, 3)."s\n";
technicalContext(50, 500);
require __DIR__.'/publication-admin-db.php';
putenv($catalogBefore === false ? 'DEWAWI_BERGCOLD_CATALOG_DIR' : 'DEWAWI_BERGCOLD_CATALOG_DIR='.$catalogBefore); putenv($publicationBefore === false ? 'DEWAWI_BERGCOLD_PUBLICATION_DIR' : 'DEWAWI_BERGCOLD_PUBLICATION_DIR='.$publicationBefore);
