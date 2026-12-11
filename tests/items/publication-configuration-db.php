<?php

// Run only inside the existing disposable envelope/publication database fixture.
(function() use ($db, $admin, $adminSite, $selectionFixture, $settingsInput, $scope, $adapter, $check, $reject, $path, $values, $items, $originals) {
	$ids = $selectionFixture['machines']; $formId = $selectionFixture['formid'];
	$db->update('item', ['deleted' => 0], ['id IN (?)' => $ids]);
	$configuration = array_intersect_key($settingsInput, array_flip(['fields','ranges']));
	$configuration += ['formid' => $formId, 'enabled' => 1, 'machines' => $ids, 'categories' => []];
	$loadForm = fn() => $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ?', [$formId]);
	$settings = json_decode($loadForm()['fields'], true)['_settings']['selection'];
	$manifestPath = $path.'/500-'.$adminSite.'-'.hash('sha256', $settings['publication_key']).'.json';
	$legacyBytes = file_get_contents($manifestPath); $legacy = json_decode($legacyBytes);
	$check((int)$legacy->format_version === 2 && isset($legacy->expires_at), 'Finite legacy fixture missing');
	$admin->options($adminSite, $formId);
	$check(file_get_contents($manifestPath) === $legacyBytes, 'Reading settings extended a finite configuration');
	$legacy->status = 'published'; $legacy->expires_at = '2000-01-01T00:00:00Z';
	file_put_contents($manifestPath, json_encode($legacy), LOCK_EX);
	$scope(500, $adminSite); $publicInputs = ['water_outlet_degC' => '10', 'ambient_degC' => '25', 'required_cooling_kW' => '0.1'];
	$reject(fn() => $adapter->compare($settings, $publicInputs), 'Expired finite configuration remained active');
	technicalContext(50, 500);
	$check($admin->options($adminSite, $formId)['status'] === 'expired', 'Legacy expiration not explained');
	file_put_contents($manifestPath, $legacyBytes, LOCK_EX);
	// A fresh disabled configuration needs no fabricated catalog or rights record.
	$unbound = json_decode($loadForm()['fields'], true);
	foreach(['publication_key','catalog_key','catalog_revision','catalog_sha256'] as $field) unset($unbound['_settings']['selection'][$field]);
	$db->insert('shopinquiryform', ['clientid' => 500, 'shopid' => $adminSite, 'title' => 'Initially disabled configuration', 'fields' => json_encode($unbound)]);
	$initialFormId = (int)$db->lastInsertId();
	$initial = array_replace($configuration, ['formid' => $initialFormId, 'enabled' => 0, 'machines' => [$ids[0]]]);
	$admin->save($adminSite, $initial, '');
	$initialOptions = $admin->options($adminSite, $initialFormId);
	$check($initialOptions['status'] === 'disabled' && $initialOptions['values']['machines'] === [$ids[0]], 'Initially disabled settings lost');
	$initialSettings = json_decode($db->fetchOne('SELECT fields FROM shopinquiryform WHERE id = ?', [$initialFormId]), true)['_settings']['selection'];
	$check(!isset($initialSettings['catalog_key']), 'Disabled configuration fabricated technical bindings');
	$admin->save($adminSite, array_replace($initial, ['enabled' => 1]), $initialOptions['etag']);
	$initialPath = $path.'/500-'.$adminSite.'-'.hash('sha256', 'website:'.$adminSite.':form:'.$initialFormId.':bergcold').'.json';
	$initialManifest = json_decode(file_get_contents($initialPath));
	$check($initialManifest->status === 'published' && empty($initialManifest->rights_records) && !isset($initialManifest->rights), 'Fresh activation invented rights evidence');
	$admin->save($adminSite, $configuration, hash('sha256', $legacyBytes));
	$manifest = json_decode(file_get_contents($manifestPath));
	$check($manifest->format_version === 3 && $manifest->validity->mode === 'indefinite' && !isset($manifest->expires_at) && !isset($manifest->rights), 'New activation fabricates expiry or rights');
	$check($manifest->operator_decision->kind === 'operator_configuration' && $manifest->operator_decision->actorid === 50 && count($manifest->machines) === 45 && $manifest->provenance->source_sha256s, 'Operator decision or complete technical provenance missing');
	$check($manifest->rights_records[0] == json_decode($legacyBytes)->rights, 'Existing rights record changed or discarded');
	$check($admin->options($adminSite, $formId)['status'] === 'enabled', 'Valid enabled configuration not recognized');
	$settings = json_decode($loadForm()['fields'], true)['_settings']['selection'];
	$scope(500, $adminSite); $comparison = $adapter->compare($settings, $publicInputs);
	$check(count($comparison['candidates']) === 3 && !$comparison['eligible'], 'Indefinite configuration bypassed safety or failed public comparison');
	$form = $loadForm(); $config = json_decode($form['fields'], true); $mapping = $config['_settings']['selection'];
	$inquiryValues = array_replace($values, [$mapping['water_field'] => '10', $mapping['ambient_field'] => '25', $mapping['capacity_field'] => '0.1', $mapping['item_field'] => $comparison['candidates'][0]['choice']]);
	$token = bin2hex(random_bytes(16)); $saved = $adapter->submit($form, $inquiryValues, ['email' => 'synthetic-configuration@example.test'], $token);
	$evidence = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$saved['id']]);
	$check(str_contains($evidence, 'operator_configuration') && str_contains($evidence, 'indefinite'), 'Historical evidence lost activation semantics');
	// Simulate an activation older than 30 days without changing the technical evidence.
	$manifest->valid_from = $manifest->operator_decision->saved_at = gmdate('Y-m-d\TH:i:s\Z', time()-40*86400);
	file_put_contents($manifestPath, json_encode($manifest), LOCK_EX);
	$check(count($adapter->compare($settings, $publicInputs)['candidates']) === 3, 'Indefinite activation expires after 30 days');
	technicalContext(50, 500);
	$stableBytes = file_get_contents($manifestPath); $stableForm = $loadForm()['fields']; $etag = hash('sha256', $stableBytes);
	$bad = $configuration; $bad['ranges']['ambient_degC'] = ['min' => 10, 'max' => 0];
	$reject(fn() => $admin->save($adminSite, $bad, $etag), 'Invalid ranges saved');
	foreach([['shopenabled' => 0], ['deleted' => 1], ['clientid' => 200]] as $change) {
		$db->update('item', $change, ['id = ?' => $ids[0]]);
		$reject(fn() => $admin->save($adminSite, $configuration, $etag), 'Unavailable/foreign machine activated');
		$db->update('item', array_intersect_key(['shopenabled' => 1, 'deleted' => 0, 'clientid' => 500], $change), ['id = ?' => $ids[0]]);
	}
	$db->query("CREATE TRIGGER configuration_save_failure BEFORE UPDATE ON shopinquiryform FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic configuration failure'");
	try { $admin->save($adminSite, $configuration, $etag); throw new RuntimeException('Failed persistence accepted'); }
	catch(Zend_Db_Exception $e) { $check(true, 'Configuration persistence failure rejected'); }
	finally { $db->query('DROP TRIGGER configuration_save_failure'); }
	$check(file_get_contents($manifestPath) === $stableBytes && $loadForm()['fields'] === $stableForm, 'Failed save changed previous valid configuration');
	$attribute = $db->fetchRow("SELECT * FROM itematr WHERE parentid = ? AND title = 'Aufstellung' AND deleted = 0", [$ids[0]]);
	$db->update('itematr', ['description' => 'Updated synthetic configuration'], ['id = ?' => $attribute['id']]);
	$scope(500, $adminSite); $reject(fn() => $adapter->compare($settings, $publicInputs), 'Changed attributes accepted against old bindings');
	technicalContext(50, 500);
	$check($admin->options($adminSite, $formId)['status'] === 'needs_refresh', 'Changed technical bindings not explained');
	$admin->save($adminSite, $configuration, $etag);
	$reject(fn() => $admin->save($adminSite, $configuration, $etag), 'Concurrent stale configuration overwrote a newer save');
	$etag = hash_file('sha256', $manifestPath);
	// Technical invalidity must never prevent disabling the configured feature.
	$db->update('item', ['shopenabled' => 0], ['id = ?' => $ids[0]]);
	$disabled = array_replace($configuration, ['enabled' => 0]); $admin->save($adminSite, $disabled, $etag);
	$loaded = $admin->options($adminSite, $formId);
	$check($loaded['status'] === 'disabled' && $loaded['values']['machines'] === $ids, 'Disable lost saved machine selection');
	$settings = json_decode($loadForm()['fields'], true)['_settings']['selection'];
	$scope(500, $adminSite); $reject(fn() => $adapter->compare($settings, $publicInputs), 'Disabled configuration calculates');
	$fallback = (new Shops_Service_InquirySelection())->evaluate(Shops_Model_FormConfig::normalize($config), $config['_settings'], array_replace($inquiryValues, [$mapping['item_field'] => '']), []);
	$check($fallback['selected'] === null && !$fallback['invalid'], 'Disable removed manual inquiry fallback');
	$check(!$adapter->submit($form, $inquiryValues, [], $token)['inserted'] && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$saved['id']]) === $evidence, 'Disable changed history/replay');
	technicalContext(50, 500); $etag = hash_file('sha256', $manifestPath);
	$reject(fn() => $admin->save($adminSite, $configuration, $etag), 'Reactivation skipped visibility validation');
	$db->update('item', ['shopenabled' => 1], ['id = ?' => $ids[0]]); $admin->save($adminSite, $configuration, $etag);
	$files = new Items_Service_TechnicalFiles(); $model = array_key_first($items); $compressor = $items[$model]; $active = $files->active($compressor);
	$files->activate($originals[$model]['reference']);
	$settings = json_decode($loadForm()['fields'], true)['_settings']['selection'];
	$scope(500, $adminSite); $reject(fn() => $adapter->compare($settings, $publicInputs), 'Changed compressor revision accepted');
	technicalContext(50, 500); $files->activate($active);
	$db->update('itematr', ['description' => $attribute['description']], ['id = ?' => $attribute['id']]);
	$admin->save($adminSite, $disabled, hash_file('sha256', $manifestPath));
	// Keep independent global-discovery fixtures unchanged until the administration browser tests.
	$db->update('item', ['deleted' => 1], ['id IN (?)' => $ids]);
	echo "PASS: single-save 45-machine activation, indefinite validity, finite compatibility, provenance/rights separation, rollback, concurrency, refresh, disable/reactivate and immutable replay\n";
})();
