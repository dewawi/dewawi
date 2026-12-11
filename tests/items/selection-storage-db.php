<?php

// Included only by the disposable technical-data harness.
(function() use ($db, $checks) {
	$before = $checks;
	class SyntheticSelectionMethods extends Items_Service_SelectionMethods {
		protected function definitions(): array {
			return parent::definitions() + ['synthetic_pressure' => ['id' => 'synthetic_pressure', 'version' => 'synthetic_v1', 'product_type' => 'synthetic_component',
				'parameters' => ['pressure_Pa' => ['type' => 'number', 'unit' => 'Pa', 'minimum_exclusive' => '0', 'default' => [1,100]]], 'required_fields' => ['model'], 'optional_fields' => ['pressure_drop']],
				'synthetic_property' => ['id' => 'synthetic_property', 'version' => 'synthetic_v1', 'product_type' => 'synthetic_component', 'parameters' => ['material' => ['type' => 'enum', 'values' => ['steel','copper']]], 'required_fields' => ['model'], 'optional_fields' => []]];
		}
	}
	$methods = new SyntheticSelectionMethods(); $store = new Items_Service_SelectionStore($db, $methods);
	foreach([[120,100],[121,100],[220,200]] as [$id,$owner]) $db->insert('shop', ['id' => $id, 'clientid' => $owner, 'activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1]);
	foreach([[866,120,100],[867,120,100],[868,121,100],[869,220,200]] as [$id,$shop,$owner]) $db->insert('shopinquiryform', ['id' => $id, 'shopid' => $shop, 'clientid' => $owner, 'fields' => '{}']);
	$db->insert('category', ['id' => 700, 'clientid' => 100, 'shopid' => 120, 'type' => 'shop', 'activated' => 1]);
	$ids = [];
	foreach(range(1,45) as $n) { $db->insert('item', ['clientid' => 100, 'shopid' => 120, 'shopcatid' => 700, 'shopenabled' => 1, 'sku' => 'SELECTION-STORAGE-'.$n]); $ids[] = (int)$db->lastInsertId(); }
	$scope = ['clientid' => 100, 'shopid' => 120, 'formid' => 866, 'configuration_key' => Items_Service_SelectionStore::key(120,866,'bergcold'), 'method' => 'bergcold', 'visibility' => 'public', 'actorid' => 10];
	$input = ['enabled' => 0, 'items' => $ids, 'parameters' => ['water_outlet_degC' => ['min' => -10,'max' => 25], 'ambient_degC' => ['min' => -20,'max' => 45], 'required_cooling_kW' => ['min' => '0.1','max' => 1000]], 'output_fields' => ['price']];
	$body = fn() => ['catalog' => null, 'publication' => null];
	$bind = fn($form,$revision) => json_encode(['revision' => $revision['revision'], 'sha256' => $revision['sha256']]);
	$first = $store->commit($scope,$input,'',$body,$bind);
	$load = fn() => $store->find(100,120,866,$scope['configuration_key']);
	checkTechnical($first['revision'] === 1 && count($load()['configuration']['items']) === 45 && strlen($load()['sha256']) === 64, 'Disabled 45-item database configuration lost');
	checkTechnical($load()['configuration']['enabled'] === 0 && $load()['row']['expires_at'] === null && $load()['identity']['method'] === Items_Service_SelectionMethods::COOLING, 'Activation, indefinite validity or legacy method alias changed');
	checkTechnical(json_decode($db->fetchOne('SELECT fields FROM shopinquiryform WHERE id=866'),true)['sha256'] === $first['sha256'], 'Form binding not atomically written');
	checkTechnical(count($store->history(100,120,866,$scope['configuration_key'])) === 1, 'Revision history absent');
	$reject = function($action,$message) use ($load,$first) { rejectsTechnical($action,$message); checkTechnical($load()['sha256'] === $first['sha256'], 'Rejected operation changed current configuration'); };
	$reject(fn() => $store->commit($scope,$input,'',$body,$bind), 'Stale hash accepted');
	$reject(fn() => $store->commit(array_replace($scope,['formid' => 867]),$input,$first['sha256'],$body,$bind), 'Configuration overwritten by another form');
	$reject(fn() => $store->commit(array_replace($scope,['clientid' => 200]),$input,'',$body,$bind), 'Foreign tenant/form accepted');
	$reject(fn() => $store->commit(array_replace($scope,['method' => 'php:system']),$input,$first['sha256'],$body,$bind), 'Unregistered executable method accepted');
	$bad = $input; $bad['parameters']['pressure_Pa'] = ['min' => 1,'max' => 2];
	$reject(fn() => $store->commit($scope,$bad,$first['sha256'],$body,$bind), 'Foreign method parameter accepted');
	$bad = $input; $bad['output_fields'][] = 'coefficients';
	$reject(fn() => $store->commit($scope,$bad,$first['sha256'],$body,$bind), 'Private output field accepted');
	$db->insert('item', ['clientid' => 200, 'sku' => 'FOREIGN-SELECTION-STORAGE']); $foreign = (int)$db->lastInsertId();
	$reject(fn() => $store->commit($scope,array_replace($input,['items' => [$foreign]]),$first['sha256'],$body,$bind), 'Foreign item accepted in a disabled configuration');
	$reject(fn() => $store->commit($scope,array_replace($input,['enabled' => 1]),$first['sha256'],$body,$bind), 'Enabled configuration without technical catalog accepted');
	$db->query("CREATE TRIGGER selection_binding_failure BEFORE UPDATE ON shopinquiryform FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic selection failure'");
	try { $reject(fn() => $store->commit($scope,$input,$first['sha256'],$body,$bind), 'Binding failure did not roll back'); }
	finally { $db->query('DROP TRIGGER selection_binding_failure'); }
	checkTechnical(count($store->history(100,120,866,$scope['configuration_key'])) === 1, 'Failed transaction appended history');
	$revision = $load()['row'];
	$db->update('selectionrevision',['expires_at' => '2099-01-01 00:00:00'],['id = ?' => $revision['id']]);
	rejectsTechnical($load,'Validity outside the hashed payload trusted');
	$db->update('selectionrevision',['expires_at' => null],['id = ?' => $revision['id']]);
	$db->update('selectionrevision',['payload_json' => '{}'],['id = ?' => $revision['id']]);
	rejectsTechnical($load,'Tampered immutable payload trusted');
	$db->update('selectionrevision',['payload_json' => $revision['payload_json']],['id = ?' => $revision['id']]);
	$secondScope = array_replace($scope,['formid' => 867,'method' => 'synthetic_pressure','configuration_key' => 'synthetic:pressure','visibility' => 'internal']);
	$pressure = ['enabled' => 0,'items' => [],'parameters' => ['pressure_Pa' => ['min' => 1,'max' => 100]],'output_fields' => ['pressure_drop']];
	$second = $store->commit($secondScope,$pressure,'',$body,$bind);
	checkTechnical($second['configuration']['output_fields'] === ['model','pressure_drop'] && $load()['sha256'] === $first['sha256'], 'Independent method contracts or configurations mixed');
	$properties = ['enabled' => 0,'items' => [],'parameters' => ['material' => ['values' => ['steel']]],'output_fields' => []];
	$propertyScope = array_replace($scope,['formid' => 868,'shopid' => 121,'method' => 'synthetic_property','configuration_key' => 'synthetic:properties']);
	$property = $store->commit($propertyScope,$properties,'',$body,$bind);
	checkTechnical($property['configuration']['parameters']->material->values === ['steel'], 'Property-based parameter contract unavailable');
	$properties['parameters']['material']['values'] = ['unsafe material'];
	rejectsTechnical(fn() => $store->commit($propertyScope,$properties,$property['sha256'],$body,$bind),'Unregistered property value accepted');
	$third = $store->commit(array_replace($secondScope,['clientid' => 200,'shopid' => 220,'formid' => 869,'actorid' => 20]),$pressure,'',$body,$bind);
	checkTechnical($third['identity']['id'] !== $second['identity']['id'] && !$store->find(100,220,869,'synthetic:pressure'), 'Tenant identity isolation failed');
	$bodyOrigin = fn() => ['catalog' => null,'publication' => null,'origin' => (object)['kind' => 'synthetic_legacy_fixture']];
	$legacyScope = array_replace($scope,['formid' => 867,'configuration_key' => 'synthetic:legacy-config']);
	$legacy = $store->commit($legacyScope,$input,'',$bodyOrigin,$bind,null,'synthetic:legacy');
	$legacy = $store->commit($legacyScope,$input,$legacy['sha256'],$bodyOrigin,$bind,null,'synthetic:legacy');
	checkTechnical($store->legacyAuthority(100,120,'synthetic:legacy'), 'Legacy authority marker absent');
	rejectsTechnical(fn() => $store->commit(array_replace($scope,['formid' => 867,'configuration_key' => 'synthetic:duplicate']),$input,'',$bodyOrigin,$bind,null,'synthetic:legacy'),'Competing legacy ownership accepted');
	checkTechnical($legacy['revision'] === 2 && count($store->history(100,120,867,$legacyScope['configuration_key'])) === 2, 'Immutable revision append failed');
	$other = Zend_Db::factory('Pdo_Mysql', array_replace($db->getConfig(),['dbname' => 'technical_upgrade']));
	$missing = new Items_Service_SelectionStore($other,$methods);
	checkTechnical(!$missing->available(), 'Pre-migration schema inferred as upgraded');
	rejectsTechnical(fn() => $missing->find(100,120,866,'synthetic:pressure'),'Missing schema silently initialized');
	checkTechnical((int)$other->fetchOne("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'selection%'") === 0,'Read path ran DDL');
	echo 'PASS: generic selection database contracts, numeric/enum parameters, 45 disabled items, immutable history, rollback, stale writes, tenant/form/item isolation, source authority and no runtime DDL'.PHP_EOL;
})();
