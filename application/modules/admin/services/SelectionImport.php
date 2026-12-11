<?php

// Deliberate, private takeover only. Regular configuration never invokes legacy storage.
class Admin_Service_SelectionImport
{
	public function run(int $site, int $formId, bool $write = false, array $expected = []): array
	{
		$context = (new Admin_Service_SelectionConfiguration())->context($site,true);
		$db = Zend_Db_Table::getDefaultAdapter();
		$form = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND shopid = ? AND clientid = ? AND deleted = 0',[$formId,$site,$context['owner']]);
		if(!$form) throw new DomainException('SELECTION_FORM');
		$config = Shops_Model_FormConfig::decode($form['fields']); $settings = $config['_settings']['selection'] ?? [];
		$methods = new Items_Service_SelectionMethods(); $method = $methods->definition((string)($settings['method'] ?? ''));
		$implementation = $methods->implementation($method['id']); $implementation->formSettings(Shops_Model_FormConfig::normalize($config),$settings);
		if(($settings['storage'] ?? null) === 'database' || !isset($settings['publication_key'])) throw new DomainException('SELECTION_SOURCE_CONFLICT');
		$store = new Items_Service_SelectionStore();
		if($store->legacyAuthority($context['owner'],$site,$settings['publication_key'])) throw new DomainException('SELECTION_SOURCE_CONFLICT');
		$lock = Items_Service_CsvImport::lockName($db,$context['owner']);
		if((int)$db->fetchOne('SELECT GET_LOCK(?, 10)',[$lock]) !== 1) throw new DomainException('SELECTION_BUSY');
		try {
			return (new Items_Service_TechnicalDataset())->withFileRevision(function() use ($implementation,$context,$site,$formId,$settings,$form,$config,$method,$methods,$store,$write,$expected) {
				return $implementation->withLegacy($context,$settings,$formId,function($legacy) use ($context,$site,$formId,$settings,$form,$config,$method,$methods,$store,$write,$expected) {
					$configuration = $methods->configuration($method['id'],$legacy['configuration']);
					$scope = ['clientid' => $context['owner'],'shopid' => $site,'formid' => $formId,'configuration_key' => Items_Service_SelectionStore::key($site,$formId,$method['id']),'method' => $method['id'],'visibility' => 'public','actorid' => $context['actor']];
					if($store->find($context['owner'],$site,$formId,$scope['configuration_key'])) throw new DomainException('SELECTION_SOURCE_CONFLICT');
					$store->validateReferences($context['owner'],$site,$formId,'public',$configuration);
					$result = ['status' => 'review_required','configuration_key' => $scope['configuration_key'],'manifest_sha256' => $legacy['manifest_sha256'],'catalog_file_sha256' => $legacy['catalog_file_sha256'],'enabled' => $configuration['enabled'],'valid_from' => $legacy['validity']['valid_from'],'expires_at' => $legacy['validity']['expires_at'],'articles' => count($configuration['items'])];
					if(!$write) return $result;
					if(array_keys($expected) !== ['manifest_sha256','catalog_file_sha256'] || $expected['manifest_sha256'] !== $legacy['manifest_sha256'] || $expected['catalog_file_sha256'] !== $legacy['catalog_file_sha256']) throw new DomainException('SELECTION_STALE');
					$saved = $store->commit($scope,$configuration,'',fn() => ['catalog' => $legacy['catalog'],'publication' => $legacy['publication'],'origin' => (object)['kind' => 'legacy_file','import_revision' => 1,'manifest_sha256' => $legacy['manifest_sha256'],'catalog_file_sha256' => $legacy['catalog_file_sha256']]],function($current,$saved) use ($form,$config,$legacy) {
						if($current['fields'] !== $form['fields']) throw new DomainException('SELECTION_STALE');
						($legacy['assertCurrent'])();
						return Admin_Service_SelectionConfiguration::bind($config,$saved);
					},$legacy['validity'],$settings['publication_key']);
					return array_replace($result,['status' => 'imported','revision' => $saved['revision'],'sha256' => $saved['sha256']]);
				});
			});
		} finally { $db->fetchOne('SELECT RELEASE_LOCK(?)',[$lock]); }
	}
}
