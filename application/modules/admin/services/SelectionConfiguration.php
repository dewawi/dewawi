<?php

class Admin_Service_SelectionConfiguration
{
	public const ITEM_LIMIT = Items_Service_SelectionCandidates::LIMIT;
	private Items_Service_SelectionMethods $methods;
	private Items_Service_SelectionStore $store;

	public function __construct(?Items_Service_SelectionMethods $methods = null)
	{
		$this->methods = $methods ?? new Items_Service_SelectionMethods(); $this->store = new Items_Service_SelectionStore(null,$this->methods);
	}

	public function context(int $siteId, bool $technical = false): array
	{
		(new Shops_Service_ShippingConfiguration())->requireAdmin();
		if(Zend_Registry::isRegistered('SiteContext')) throw new DomainException('Forbidden',403);
		$user = Zend_Registry::get('User'); $account = (new Users_Model_DbTable_User())->getActiveUserById((int)$user['id']);
		if(!$account || empty($account['admin']) || (int)(Zend_Auth::getInstance()->getIdentity()->id ?? 0) !== (int)$account['id']) throw new DomainException('Forbidden',403);
		$site = (new Admin_Model_DbTable_Shop())->getById($siteId); if(!$site) throw new DomainException('Not found',404);
		if($technical && (new Items_Service_TechnicalDataset())->fileContext(true)['owner'] !== (int)$site['clientid']) throw new DomainException('Forbidden',403);
		return ['site' => $site,'owner' => (int)$site['clientid'],'actor' => (int)$account['id']];
	}

	private function form(array $context, int $id): array
	{
		$row = Zend_Db_Table::getDefaultAdapter()->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND shopid = ? AND clientid = ? AND deleted = 0',[$id,$context['site']['id'],$context['owner']]);
		if(!$row) throw new DomainException('SELECTION_FORM');
		$config = Shops_Model_FormConfig::decode($row['fields']); $settings = $config['_settings']['selection'] ?? [];
		$method = $this->methods->definition((string)($settings['method'] ?? ''));
		$this->methods->implementation($method['id'])->formSettings(Shops_Model_FormConfig::normalize($config),$settings);
		return ['row' => $row,'config' => $config,'settings' => $settings,'method' => $method];
	}

	public function options(int $siteId, ?int $formId = null, array $browse = [], ?array $selected = null): array
	{
		$c = $this->context($siteId); $forms = []; $db = Zend_Db_Table::getDefaultAdapter();
		foreach($db->fetchAll('SELECT id,title FROM shopinquiryform WHERE shopid = ? AND clientid = ? AND deleted = 0 ORDER BY id',[$siteId,$c['owner']]) as $row) {
			try { $this->form($c,(int)$row['id']); $forms[] = $row; } catch(DomainException|InvalidArgumentException $e) { continue; }
		}
		$formId = $formId ?? (int)($forms[0]['id'] ?? 0);
		if(!$formId) return $c + ['forms' => [],'values' => [],'load_error' => null];
		$form = $this->form($c,$formId); $method = $form['method']; $settings = $form['settings'];
		$parameters = $this->methods->implementation($method['id'])->parameters($form['config'],$settings);
		$values = ['formid' => $formId,'enabled' => 0,'items' => [],'parameters' => $parameters,'output_fields' => []];
		$status = 'disabled'; $error = null; $stored = null; $etag = ''; $legacy = false; $legacyExpiry = null;
		try {
			if($this->methods->implementation($method['id'])->legacyBound($settings)) {
				$legacy = true;
				$old = $this->methods->implementation($method['id'])->legacyOptions($siteId,$formId);
				$values = $old['values']; $status = $old['status']; $legacyExpiry = $old['expiry'];
			} else {
				$key = $settings['configuration_key'] ?? Items_Service_SelectionStore::key($siteId,$formId,$method['id']);
				$stored = $this->store->find($c['owner'],$siteId,$formId,$key);
				if(($stored && (($settings['storage'] ?? null) !== 'database' || (int)$settings['configuration_formid'] !== $formId || $stored['identity']['method'] !== $method['id'])) || (($settings['storage'] ?? null) === 'database' && (!$stored || (int)$settings['configuration_revision'] !== $stored['revision'] || !hash_equals($settings['configuration_sha256'],$stored['sha256'])))) throw new DomainException('SELECTION_BINDING');
				if($stored) {
					$values = ['formid' => $formId] + $stored['configuration']; $etag = $stored['sha256'];
					$status = $values['enabled'] ? 'enabled' : 'disabled';
					if($stored['row']['expires_at'] !== null && strtotime($stored['row']['expires_at'].' UTC') <= time()) { $status = 'expired'; $values['enabled'] = 0; }
					$legacyExpiry = $stored['row']['expires_at'];
				}
			}
		} catch(DomainException|InvalidArgumentException|RuntimeException|Zend_Db_Exception $e) {
			$error = str_starts_with($e->getMessage(),'SELECTION_') ? $e->getMessage() : 'SELECTION_UNAVAILABLE';
		}
		$configured = $values['items']; if($selected !== null) $values['items'] = Items_Service_SelectionCandidates::ids($selected);
		$choices = (new Items_Service_SelectionCandidates($c['owner'],$siteId,$method['id'],$this->methods))->browse($values['items'],$browse);
		if($status === 'enabled' && (array_diff($configured,$values['items']) || array_diff($values['items'],$configured))) $status = 'draft';
		$summary = ['selected' => count($choices['selected']),'ready' => 0];
		foreach($choices['selected'] as $item) if(!empty($item['available']) && ($choices['diagnostics'][$item['id']]['state'] ?? '') === 'ready') $summary['ready']++;
		$summary['unavailable'] = $summary['selected'] - $summary['ready'];
		$imported = $stored && ($stored['payload']->origin->kind ?? null) === 'legacy_file' && (int)($stored['payload']->origin->import_revision ?? 0) === $stored['revision'];
		if($status === 'enabled' && $imported && $this->methods->implementation($method['id'])->needsRefresh($stored['payload']->catalog,$choices['selected'],$choices['diagnostics'])) $status = 'needs_refresh';
		elseif($status === 'enabled' && $summary['unavailable']) $status = $summary['ready'] ? 'partial' : 'unavailable';
		return $c + ['forms' => $forms,'values' => $values,'method' => $method,'etag' => $etag,'status' => $status,'summary' => $summary,'load_error' => $error,'legacy' => $legacy,'legacy_expiry' => $legacyExpiry] + $choices;
	}

	public function diagnosticKey(string $method, string $reason): string { return $this->methods->implementation($method)->diagnosticKey($reason); }

	public function save(int $siteId, array $input, string $expected): void
	{
		if(array_diff(array_keys($input),['formid','enabled','items','categories','parameters','output_fields'])) throw new InvalidArgumentException('SELECTION_INPUT');
		$c = $this->context($siteId); $form = $this->form($c,(int)($input['formid'] ?? 0)); $method = $form['method'];
		if($this->methods->implementation($method['id'])->legacyBound($form['settings'])) throw new DomainException('SELECTION_LEGACY_IMPORT_REQUIRED');
		$enabled = in_array($input['enabled'] ?? 0,[1,'1'],true);
		if($enabled && !empty($method['requires_technical'])) $c = $this->context($siteId,true);
		$ids = Items_Service_SelectionCandidates::ids($input['items'] ?? []); $categories = Items_Service_SelectionCandidates::ids($input['categories'] ?? []);
		if(count($ids) > self::ITEM_LIMIT) throw new DomainException('SELECTION_LIMIT');
		$chooser = new Items_Service_SelectionCandidates($c['owner'],$siteId,$method['id'],$this->methods);
		$rows = array_column(Zend_Db_Table::getDefaultAdapter()->fetchAll($chooser->selection($ids,$categories,$enabled)->order('i.id')->limit(self::ITEM_LIMIT+1)),null,'id');
		if(count($rows) > self::ITEM_LIMIT) throw new DomainException('SELECTION_LIMIT');
		if($enabled && (array_diff($ids,array_keys($rows)) || !$rows)) throw new DomainException('SELECTION_ITEMS');
		$ids = array_values(array_unique(array_merge($enabled ? [] : $ids,array_map('intval',array_keys($rows))))); sort($ids,SORT_NUMERIC);
		$configuration = $this->methods->configuration($method['id'],['enabled' => $input['enabled'] ?? 0,'items' => $ids,'parameters' => $input['parameters'] ?? [],'output_fields' => $input['output_fields'] ?? []]);
		$scope = ['clientid' => $c['owner'],'shopid' => $siteId,'formid' => (int)$form['row']['id'],'configuration_key' => $form['settings']['configuration_key'] ?? Items_Service_SelectionStore::key($siteId,(int)$form['row']['id'],$method['id']),'method' => $method['id'],'visibility' => 'public','actorid' => $c['actor']];
		$db = Zend_Db_Table::getDefaultAdapter(); $lock = Items_Service_CsvImport::lockName($db,$c['owner']);
		if((int)$db->fetchOne('SELECT GET_LOCK(?, 10)',[$lock]) !== 1) throw new DomainException('SELECTION_BUSY');
		try {
			$save = function() use ($scope,$configuration,$rows,$expected,$form,$method) {
				$implementation = $this->methods->implementation($method['id']);
				$prepared = $configuration['enabled'] ? $implementation->prepareSelection(array_values($rows)) : null;
				$this->store->commit($scope,$configuration,$expected,fn($identity,$revision,$previous,$values) => $implementation->publication($scope,$values,$prepared,$identity,$revision,$previous),function($current,$saved) use ($form) {
					if($current['fields'] !== $form['row']['fields']) throw new DomainException('SELECTION_STALE');
					return self::bind($form['config'],$saved);
				});
			};
			if($configuration['enabled'] && !empty($method['requires_technical'])) (new Items_Service_TechnicalDataset())->withFileRevision($save); else $save();
		} finally { $db->fetchOne('SELECT RELEASE_LOCK(?)',[$lock]); }
	}

	public static function bind(array $config, array $saved): string
	{
		$selection = $config['_settings']['selection']; $publication = $saved['payload']->publication;
		$selection = array_replace($selection,['storage' => 'database','configuration_key' => $saved['identity']['configuration_key'],'configuration_revision' => $saved['revision'],'configuration_sha256' => $saved['sha256'],'configuration_formid' => (int)$saved['identity']['formid']]);
		foreach(['catalog_key','catalog_revision','catalog_sha256'] as $name) unset($selection[$name]);
		$selection = array_replace($selection,(new Items_Service_SelectionMethods())->implementation($saved['identity']['method'])->bindings($publication));
		$config['_settings']['selection'] = $selection; Shops_Model_FormConfig::normalize($config);
		return json_encode($config,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
	}
}
