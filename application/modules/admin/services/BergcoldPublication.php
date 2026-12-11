<?php

// Website administration writes the existing publication contracts, never a second catalog store.
class Admin_Service_BergcoldPublication
{
	public const MACHINE_LIMIT = 100;
	public const PAGE_SIZE = 25;
	private function context(int $siteId, bool $technical = false): array
	{
		$access = new Shops_Service_ShippingConfiguration(); $access->requireAdmin();
		if(Zend_Registry::isRegistered('SiteContext')) throw new DomainException('Forbidden', 403);
		$user = Zend_Registry::get('User');
		$account = (new Users_Model_DbTable_User())->getActiveUserById((int)$user['id']);
		if(!$account || empty($account['admin']) || (int)(Zend_Auth::getInstance()->getIdentity()->id ?? 0) !== (int)$account['id']) throw new DomainException('Forbidden', 403);
		$site = (new Admin_Model_DbTable_Shop())->getById($siteId);
		if(!$site) throw new DomainException('Not found', 404);
		if($technical && (new Items_Service_TechnicalDataset())->fileContext(true)['owner'] !== (int)$site['clientid']) throw new DomainException('Forbidden', 403);
		return ['site' => $site, 'owner' => (int)$site['clientid'], 'actor' => (int)$account['id']];
	}

	private function form(array $c, int $id): array
	{
		$row = Zend_Db_Table::getDefaultAdapter()->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND clientid = ? AND shopid = ? AND deleted = 0', [$id, $c['owner'], $c['site']['id']]);
		if(!$row) throw new DomainException('ADMIN_BERGCOLD_FORM');
		$config = Shops_Model_FormConfig::decode($row['fields']); $steps = Shops_Model_FormConfig::normalize($config);
		$selection = $config['_settings']['selection'] ?? [];
		if(($selection['method'] ?? '') !== 'bergcold') throw new DomainException('ADMIN_BERGCOLD_FORM');
		Shops_Model_FormConfig::bergcoldSettings($steps, $selection); return $row;
	}

	private function manifestPath(array $c, string $key): string
	{
		(new Items_Service_TechnicalSchema())->fields((object)['key' => $key], ['key' => 'key']);
		return $this->directory('DEWAWI_BERGCOLD_PUBLICATION_DIR').'/'.$c['owner'].'-'.$c['site']['id'].'-'.hash('sha256', $key).'.json';
	}

	private function directory(string $name): string
	{
		try { return Shops_Service_BergcoldPublication::directory($name); }
		catch(DomainException $e) {
			error_log('BERGCOLD protected storage unavailable: '.$name);
			throw new DomainException('ADMIN_BERGCOLD_STORAGE', 0, $e);
		}
	}

	private function machineSelect(array $c): Zend_Db_Select
	{
		return Zend_Db_Table::getDefaultAdapter()->select()->from(['i' => 'item'], ['id', 'sku', 'title', 'shopcatid'])
			->joinInner(['g' => 'category'], "g.id = i.shopcatid AND g.clientid = i.clientid AND g.shopid = i.shopid AND g.activated = 1 AND g.deleted = 0 AND g.type = 'shop'", [])
			->where('i.clientid = ?', $c['owner'])->where('i.shopid = ?', $c['site']['id'])->where('i.deleted = 0')->where('i.shopenabled = 1');
	}

	private function selectionSelect(array $c, array $ids, array $categories, bool $validateCategories = true): Zend_Db_Select
	{
		$db = Zend_Db_Table::getDefaultAdapter();
		if($categories && $validateCategories) {
			$valid = $db->fetchCol($db->select()->from('category', ['id'])->where('clientid = ?', $c['owner'])->where('shopid = ?', $c['site']['id'])
				->where("type = 'shop'")->where('activated = 1')->where('deleted = 0')->where('id IN (?)', $categories));
			if(array_diff($categories, $valid)) throw new DomainException('ADMIN_BERGCOLD_MACHINES_ERROR');
		}
		$where = [];
		if($ids) $where[] = $db->quoteInto('i.id IN (?)', $ids);
		if($categories) $where[] = '('.$db->quoteInto('i.shopcatid IN (?)', $categories).' AND '.(new Items_Service_BergcoldAttributes())->candidateCondition().')';
		return $this->machineSelect($c)->where($where ? implode(' OR ', $where) : '1 = 0');
	}

	public static function diagnosticKey(string $reason): string
	{
		$attributes = ['ITEM','SIZE','BINDING','DUPLICATE','VALUE','MISSING','COUNT','REFRIGERANT','COMPRESSOR','ACTIVE','CONDITION','REVISION','OPT_IN'];
		foreach($attributes as $key) if($reason === 'BERGCOLD_ATTRIBUTE_'.$key) return 'ADMIN_BERGCOLD_DIAG_'.$key;
		return ['operating_envelope_missing' => 'ADMIN_BERGCOLD_DIAG_ENVELOPE', 'revision_withdrawn' => 'ADMIN_BERGCOLD_DIAG_REVISION',
			'source_public_use_prohibited' => 'ADMIN_BERGCOLD_DIAG_SOURCE', 'ADMIN_BERGCOLD_MACHINE_UNAVAILABLE' => 'ADMIN_BERGCOLD_MACHINE_UNAVAILABLE',
			'ADMIN_BERGCOLD_UNAVAILABLE' => 'ADMIN_BERGCOLD_UNAVAILABLE'][$reason] ?? 'ADMIN_BERGCOLD_TECHNICAL';
	}

	private function machineDiagnostics(array $rows, int $owner): array
	{
		$diagnostics = [];
		foreach(array_chunk($rows, self::MACHINE_LIMIT) as $batch) {
			try {
				if((new Items_Service_TechnicalDataset())->fileContext(true)['owner'] !== $owner) throw new DomainException('Forbidden', 403);
				$prepared = (new Items_Service_BergcoldAttributes())->preparePublication(array_column($batch, 'sku'));
				$ready = array_column($prepared['catalog']->machines, null, 'sku'); $rejected = array_column($prepared['rejected'], null, 'sku');
				foreach($batch as $row) $diagnostics[$row['id']] = isset($ready[$row['sku']]) && !isset($rejected[$row['sku']])
					? ['state' => 'ready', 'reasons' => [], 'snapshot_sha256' => $prepared['snapshots']->{$row['sku']}['sha256']] : ['state' => 'incomplete', 'reasons' => $rejected[$row['sku']]['reasons'] ?? ['ADMIN_BERGCOLD_TECHNICAL']];
			} catch(DomainException|RuntimeException|InvalidArgumentException $e) {
				foreach($batch as $row) $diagnostics[$row['id']] = ['state' => 'unchecked', 'reasons' => ['ADMIN_BERGCOLD_UNAVAILABLE']];
			}
		}
		return $diagnostics;
	}

	public function options(int $siteId, ?int $formId = null, array $browse = [], $selected = null): array
	{
		$c = $this->context($siteId); $db = Zend_Db_Table::getDefaultAdapter(); $forms = [];
		foreach($db->fetchAll('SELECT id, title FROM shopinquiryform WHERE clientid = ? AND shopid = ? AND deleted = 0 ORDER BY id', [$c['owner'], $siteId]) as $row) {
			try { $this->form($c, (int)$row['id']); $forms[] = $row; } catch(InvalidArgumentException|DomainException $e) { continue; }
		}

		$formId = $formId ?? (int)($forms[0]['id'] ?? 0);
		$values = ['formid' => $formId, 'enabled' => 0, 'machines' => [], 'fields' => [], 'ranges' => (object)[]];
		$etag = ''; $status = 'disabled'; $saved = null; $loadError = null;
		foreach(Shops_Service_BergcoldPublication::DEFAULT_TEMPERATURE_RANGES + ['required_cooling_kW' => [0.1,1000]] as $field => [$min,$max]) $values['ranges']->$field = (object)['min' => $min, 'max' => $max];
		if($formId) {
			$form = $this->form($c, $formId); $config = Shops_Model_FormConfig::decode($form['fields']); $selection = $config['_settings']['selection'];
			foreach(Shops_Model_FormConfig::normalize($config) as $definitions) foreach($definitions as $field) if($field['name'] === $selection['capacity_field']) {
				foreach(['min','max'] as $bound) if(isset($field['attribs'][$bound])) $values['ranges']->required_cooling_kW->$bound = $field['attribs'][$bound];
			}
			try {
				$key = $selection['publication_key'] ?? 'website:'.$siteId.':form:'.$formId.':bergcold';
				$path = $this->manifestPath($c, $key);
				if(is_link($path)) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
				if(is_file($path)) {
					if(!is_readable($path) || filesize($path) > 1048576) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
					$h = @fopen($path, 'r'); if(!$h) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
					try {
						if(!flock($h, LOCK_SH | LOCK_NB)) throw new DomainException('ADMIN_BERGCOLD_BUSY');
						$bytes = stream_get_contents($h, 1048577);
						if($bytes === false || strlen($bytes) > 1048576) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
						$data = json_decode($bytes, false, 32, JSON_THROW_ON_ERROR);
						if(!$data instanceof stdClass || (int)($data->ownerid ?? 0) !== $c['owner'] || (int)($data->siteid ?? 0) !== $siteId || ($data->publication_key ?? null) !== $key) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
						if(!in_array($data->format_version ?? null, [1,2,3,'1','2','3'], true) || !in_array($data->status ?? null, ['published','revoked'], true)) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
						if((int)$data->format_version === 3 && !($data->configuration ?? null) instanceof stdClass) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
						if((int)$data->format_version !== 3) {
							if(!is_array($data->machines ?? null) || !isset($data->input_ranges)) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
							foreach($data->machines as $machine) if(!$machine instanceof stdClass || !isset($machine->itemid)) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
						}
						$loaded = (int)$data->format_version === 3 ? (array)$data->configuration : ['formid' => $formId, 'machines' => array_map(fn($m) => (int)$m->itemid, $data->machines), 'fields' => $data->machines[0]->output_fields ?? [], 'ranges' => $data->input_ranges];
						if((int)($loaded['formid'] ?? 0) !== $formId || !is_array($loaded['machines'] ?? null) || !is_array($loaded['fields'] ?? null) || !($loaded['ranges'] ?? null) instanceof stdClass) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
						$this->ids($loaded['machines']);
						$saved = $data; $etag = hash('sha256', $bytes); $values = $loaded;
						$status = $data->status === 'published' ? 'enabled' : 'disabled';
						if(isset($data->expires_at) && strtotime($data->expires_at) <= time()) $status = 'expired';
						$values['enabled'] = (int)($status === 'enabled');
					} finally { flock($h, LOCK_UN); fclose($h); }
				}
			} catch(DomainException|InvalidArgumentException|JsonException $e) { $loadError = $e->getMessage() === 'ADMIN_BERGCOLD_BUSY' ? 'ADMIN_BERGCOLD_BUSY' : 'ADMIN_BERGCOLD_STORAGE'; }
		}
		$configuredIds = $this->ids($values['machines']);
		if($selected !== null) $values['machines'] = $this->ids($selected);
		$query = is_scalar($browse['machine_query'] ?? '') ? mb_substr(trim((string)($browse['machine_query'] ?? '')), 0, 100) : '';
		$category = filter_var($browse['machine_category'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		$select = $this->machineSelect($c)->where((new Items_Service_BergcoldAttributes())->candidateCondition());
		if($query !== '') $select->where("LOCATE(?, CONCAT_WS(' ', i.sku, i.title)) > 0", $query);
		if($category) $select->where('i.shopcatid = ?', $category);
		$total = (int)$db->fetchOne((clone $select)->reset(Zend_Db_Select::COLUMNS)->columns('COUNT(*)'));
		$pages = max(1, (int)ceil($total / self::PAGE_SIZE)); $page = max(1, min($pages, (int)($browse['machine_page'] ?? 1)));
		$machines = $db->fetchAll($select->order(['i.sku', 'i.id'])->limit(self::PAGE_SIZE, ($page-1)*self::PAGE_SIZE));
		$selectedIds = $this->ids($values['machines']); $selectedRows = [];
		$eligible = $selectedIds ? array_column($db->fetchAll($this->machineSelect($c)->where('i.id IN (?)', $selectedIds)), null, 'id') : [];
		$owned = $selectedIds ? array_column($db->fetchAll($db->select()->from('item', ['id','sku','title'])->where('clientid = ?', $c['owner'])->where('id IN (?)', $selectedIds)), null, 'id') : [];
		foreach($selectedIds as $id) $selectedRows[] = ($owned[$id] ?? ['id' => $id, 'sku' => '#'.$id, 'title' => '']) + ['available' => isset($eligible[$id])];
		$inspect = array_column($machines, null, 'id') + (count($selectedIds) <= self::MACHINE_LIMIT ? $eligible : []);
		$diagnostics = $this->machineDiagnostics(array_values($inspect), $c['owner']);
		if($status === 'enabled' && $configuredIds !== $selectedIds) $status = 'draft';
		if($status === 'enabled') {
			try {
				$catalogPath = $this->directory('DEWAWI_BERGCOLD_CATALOG_DIR').'/'.$c['owner'].'-'.hash('sha256', $saved->catalog->catalog_key).'-r'.(int)$saved->catalog->revision.'.json';
				if(is_link($catalogPath) || !is_file($catalogPath) || !is_readable($catalogPath) || filesize($catalogPath) > 2097152) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
				$document = json_decode(file_get_contents($catalogPath), false, 32, JSON_THROW_ON_ERROR); $hashes = [];
				foreach($document->snapshots ?? [] as $snapshot) $hashes[(int)$snapshot->machine->id] = $snapshot->sha256;
				foreach($selectedRows as $item) if(!$item['available'] || ($diagnostics[$item['id']]['state'] ?? '') !== 'ready' || ($hashes[$item['id']] ?? '') !== ($diagnostics[$item['id']]['snapshot_sha256'] ?? null)) $status = 'needs_refresh';
			} catch(DomainException|JsonException $e) { $status = 'needs_refresh'; }
		}
		$categoryIds = $this->ids($browse['categories'] ?? []);
		$selectionCount = (int)$db->fetchOne($this->selectionSelect($c, $selectedIds, $categoryIds, false)->reset(Zend_Db_Select::COLUMNS)->columns('COUNT(*)'));
		$categories = $db->fetchAll("SELECT id, title FROM category WHERE clientid = ? AND shopid = ? AND type = 'shop' AND activated = 1 AND deleted = 0 ORDER BY title", [$c['owner'], $siteId]);
		foreach(array_diff($categoryIds, array_column($categories, 'id')) as $id) $categories[] = ['id' => $id, 'title' => '#'.$id, 'unavailable' => true];
		return $c + ['values' => $values, 'etag' => $etag, 'status' => $status, 'load_error' => $loadError, 'legacy_expiry' => $saved->expires_at ?? null, 'forms' => $forms, 'machines' => $machines, 'selected' => $selectedRows, 'diagnostics' => $diagnostics,
			'browse' => ['machine_query' => $query, 'machine_category' => $category, 'machine_page' => $page, 'pages' => $pages, 'total' => $total, 'categories' => $categoryIds, 'selection_count' => $selectionCount],
			'categories' => $categories];
	}

	public function preview(int $siteId, array $input): array
	{
		$configuration = array_key_exists('enabled', $input);
		$enabled = !$configuration || in_array($input['enabled'], [1, '1'], true);
		if($configuration && !in_array($input['enabled'], [0, 1, '0', '1'], true)) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT');
		$c = $this->context($siteId, $enabled); $db = Zend_Db_Table::getDefaultAdapter();
		if(array_diff(array_keys($input), ($configuration ? ['formid','enabled','machines','categories','fields','ranges'] : ['formid','machines','categories','fields','ranges','rights_reference','expires_at']))) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT');
		$form = $this->form($c, (int)($input['formid'] ?? 0));
		if($enabled && (empty($c['site']['activated']) || empty($c['site']['catalogenabled']) || empty($c['site']['inquiryenabled']))) throw new DomainException('ADMIN_BERGCOLD_SITE');
		$ids = $this->ids($input['machines'] ?? []); $categories = $this->ids($input['categories'] ?? []);
		if(count($ids) > self::MACHINE_LIMIT) throw new DomainException('ADMIN_BERGCOLD_SELECTION_LIMIT');
		$allowed = array_column($db->fetchAll($this->selectionSelect($c, $ids, $categories, $enabled)->order('i.id')->limit(self::MACHINE_LIMIT + 1)), null, 'id');
		if(count($allowed) > self::MACHINE_LIMIT) throw new DomainException('ADMIN_BERGCOLD_SELECTION_LIMIT');
		if($enabled && (array_diff($ids, array_keys($allowed)) || !$allowed)) throw new DomainException('ADMIN_BERGCOLD_MACHINES_ERROR');
		$ids = array_values(array_unique(array_merge($enabled ? [] : $ids, array_map('intval', array_keys($allowed))))); sort($ids, SORT_NUMERIC);
		if(count($ids) > self::MACHINE_LIMIT) throw new DomainException('ADMIN_BERGCOLD_SELECTION_LIMIT');
		$fields = (new Items_Service_TechnicalSchema())->fields((object)['fields' => $input['fields'] ?? []], ['fields' => 'list:text'])->fields; $permitted = array_merge(Shops_Service_BergcoldPublication::REQUIRED_FIELDS, Shops_Service_BergcoldPublication::OPTIONAL_FIELDS);
		if(!is_array($fields) || array_diff($fields, $permitted) || count($fields) !== count(array_unique($fields))) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT');
		$fields = array_values(array_unique(array_merge(Shops_Service_BergcoldPublication::REQUIRED_FIELDS, $fields)));
		$rangeInput = json_decode(json_encode($input['ranges'] ?? [], JSON_THROW_ON_ERROR));
		if(!$rangeInput instanceof stdClass) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT');
		$ranges = Shops_Service_BergcoldPublication::ranges($rangeInput);
		$legacy = [];
		if(!$configuration) {
			$rights = (new Items_Service_TechnicalSchema())->fields((object)['reference' => $input['rights_reference'] ?? null], ['reference' => 'text'])->reference;
			$expiry = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', (string)($input['expires_at'] ?? ''), new DateTimeZone('UTC'));
			if(!$expiry || $expiry->format('Y-m-d\TH:i:s\Z') !== $input['expires_at'] || $expiry->getTimestamp() <= time()) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT');
			$legacy = ['rights_reference' => $rights, 'expires_at' => $input['expires_at']];
		}
		$prepared = null;
		if($enabled) {
			$skus = array_map(fn($id) => $allowed[$id]['sku'], $ids);
			$prepared = (new Items_Service_BergcoldAttributes())->preparePublication($skus);
			if(count($prepared['catalog']->machines) !== count($ids) || $prepared['rejected']) throw new DomainException('ADMIN_BERGCOLD_TECHNICAL');
		}
		$key = Shops_Model_FormConfig::decode($form['fields'])['_settings']['selection']['publication_key'] ?? 'website:'.$siteId.':form:'.$form['id'].':bergcold';
		$path = $this->manifestPath($c, $key);
		if(is_link($path)) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
		$previous = is_file($path) && filesize($path) > 0 ? hash_file('sha256', $path) : null;
		$normalized = ['formid' => (int)$form['id'], 'machines' => $ids, 'categories' => [], 'fields' => $fields, 'ranges' => $ranges] + ($configuration ? ['enabled' => (int)$enabled] : $legacy);
		$binding = ['owner' => $c['owner'], 'actor' => $c['actor'], 'siteid' => $siteId, 'site' => array_intersect_key($c['site'], array_flip(['activated','catalogenabled','inquiryenabled'])), 'form_sha256' => hash('sha256', $form['fields']), 'input' => $normalized, 'publication_key' => $key, 'prepared' => $prepared, 'previous' => $previous];
		return ['binding' => $binding, 'sha256' => Items_Service_BergcoldSelection::digest($binding)];
	}

	public function save(int $siteId, array $input, string $expected): void
	{
		if(!array_key_exists('enabled', $input) || ($expected !== '' && !preg_match('/^[a-f0-9]{64}$/D', $expected))) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT');
		$plan = $this->preview($siteId, $input);
		if(($plan['binding']['previous'] ?? '') !== $expected) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
		$this->publish($siteId, $plan, true);
	}

	private function ids($values): array
	{
		if(!is_array($values) || count($values) > 1000) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT');
		$out = []; foreach($values as $value) { $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]); if(!$id) throw new InvalidArgumentException('ADMIN_BERGCOLD_INPUT'); $out[] = $id; }
		return array_values(array_unique($out));
	}

	private function write($handle, string $bytes): void
	{
		rewind($handle);
		if(fwrite($handle, $bytes) !== strlen($bytes) || !ftruncate($handle, strlen($bytes)) || !fflush($handle)) throw new RuntimeException('ADMIN_BERGCOLD_STORAGE');
		clearstatcache();
	}

	public function publish(int $siteId, array $plan, bool $authorized): void
	{
		$b = $plan['binding'] ?? []; $enabled = (int)($b['input']['enabled'] ?? 1) === 1;
		$c = $this->context($siteId, $enabled);
		if(!$authorized || ($b['actor'] ?? null) !== $c['actor'] || ($b['siteid'] ?? null) !== $siteId || !hash_equals($plan['sha256'] ?? '', Items_Service_BergcoldSelection::digest($b))) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
		$db = Zend_Db_Table::getDefaultAdapter(); $lock = Items_Service_CsvImport::lockName($db, $c['owner']);
		if((int)$db->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) throw new DomainException('ADMIN_BERGCOLD_BUSY');
		try { $persist = function() use ($siteId, $plan, $b, $c, $db, $enabled) {
			$fresh = $this->preview($siteId, $b['input']);
			if(!hash_equals($plan['sha256'], $fresh['sha256'])) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
			if($enabled) {
				$prepared = $b['prepared']; $catalog = clone $prepared['catalog'];
				$catalog->catalog_key = 'website:'.$siteId.':'.substr($plan['sha256'], 0, 32); $prepared['catalog'] = $catalog;
				$directory = $this->directory('DEWAWI_BERGCOLD_CATALOG_DIR'); $catalogPath = $directory.'/'.$c['owner'].'-'.hash('sha256', $catalog->catalog_key).'-r1.json';
				$bytes = Items_Service_BergcoldSelection::encode($prepared);
				if(is_link($catalogPath) || strlen($bytes) > 2097152) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
				if(!is_file($catalogPath)) {
					if(!is_writable($directory)) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
					$stage = tempnam($directory, '.bergcold-'); if(!$stage) throw new RuntimeException('ADMIN_BERGCOLD_STORAGE');
					try {
						$h = fopen($stage, 'w'); try { $this->write($h, $bytes); } finally { fclose($h); }
						chmod($stage, 0640); if(!rename($stage, $catalogPath)) throw new RuntimeException('ADMIN_BERGCOLD_STORAGE');
					} finally { if(is_file($stage)) unlink($stage); }
				}
				elseif(!hash_equals(hash('sha256', $bytes), hash_file('sha256', $catalogPath))) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
			}
			$form = $this->form($c, $b['input']['formid']); $config = Shops_Model_FormConfig::decode($form['fields']); $key = $b['publication_key'];
			if(array_key_exists('enabled', $b['input'])) {
				$manifest = (object)['format' => 'dewawi-bergcold-publication', 'format_version' => 3, 'publication_key' => $key, 'revision' => 1, 'ownerid' => $c['owner'], 'siteid' => $siteId,
					'status' => $enabled ? 'published' : 'revoked', 'usage' => 'preliminary_compressor_estimate', 'valid_from' => gmdate('Y-m-d\TH:i:s\Z'),
					'validity' => (object)['mode' => 'indefinite'], 'operator_decision' => (object)['kind' => 'operator_configuration', 'actorid' => $c['actor'], 'saved_at' => gmdate('Y-m-d\TH:i:s\Z')],
					'configuration' => (object)$b['input'], 'input_ranges' => $b['input']['ranges'], 'machines' => [], 'provenance' => (object)['source_sha256s' => $enabled ? $prepared['required_source_sha256s'] : []]];
				if($enabled) {
					$manifest->catalog = (object)['catalog_key' => $catalog->catalog_key, 'revision' => 1, 'sha256' => hash('sha256', Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog)))];
					foreach($catalog->machines as $m) $manifest->machines[] = (object)['sku' => $m->sku, 'manufacturersku' => $m->manufacturersku, 'stage_key' => $m->stage_key, 'itemid' => (int)$prepared['snapshots']->{$m->sku}['machine']['id'], 'output_fields' => $b['input']['fields']];
				}
			} else {
				$manifest = (object)['format' => 'dewawi-bergcold-publication', 'format_version' => 2, 'publication_key' => $key, 'revision' => 1, 'ownerid' => $c['owner'], 'siteid' => $siteId, 'status' => 'published', 'usage' => 'preliminary_compressor_estimate', 'valid_from' => gmdate('Y-m-d\TH:i:s\Z'), 'expires_at' => $b['input']['expires_at'], 'catalog' => (object)['catalog_key' => $catalog->catalog_key, 'revision' => 1, 'sha256' => hash('sha256', Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog)))], 'rights' => (object)['reference' => $b['input']['rights_reference'], 'verified_by' => 'user:'.$c['actor'], 'verified_at' => gmdate('Y-m-d\TH:i:s\Z'), 'source_sha256s' => $prepared['required_source_sha256s']], 'input_ranges' => $b['input']['ranges'], 'machines' => []];
				foreach($catalog->machines as $m) $manifest->machines[] = (object)['sku' => $m->sku, 'manufacturersku' => $m->manufacturersku, 'stage_key' => $m->stage_key, 'itemid' => (int)$prepared['snapshots']->{$m->sku}['machine']['id'], 'output_fields' => $b['input']['fields']];
			}
			$path = $this->manifestPath($c, $key); if(!is_writable(dirname($path)) || (is_file($path) && !is_writable($path))) throw new DomainException('ADMIN_BERGCOLD_STORAGE'); $h = @fopen($path, 'c+'); if(!$h) throw new RuntimeException('ADMIN_BERGCOLD_STORAGE');
			try {
				if(!flock($h, LOCK_EX | LOCK_NB)) throw new DomainException('ADMIN_BERGCOLD_BUSY');
				$old = stream_get_contents($h);
				if(($old === '' ? null : hash('sha256', $old)) !== $b['previous']) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
				if($old !== '') {
					$previous = json_decode($old, false, 32, JSON_THROW_ON_ERROR);
					if((int)$previous->ownerid !== $c['owner'] || (int)$previous->siteid !== $siteId || $previous->publication_key !== $key) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
					$manifest->revision = (int)$previous->revision + 1;
					if($manifest->format_version === 3) {
						$manifest->rights_records = $previous->rights_records ?? [];
						if(isset($previous->rights)) $manifest->rights_records[] = $previous->rights;
						if(!$enabled) foreach(['catalog', 'machines', 'provenance'] as $field) if(isset($previous->$field)) $manifest->$field = $previous->$field;
					}
				}
				if($enabled) $config['_settings']['selection'] = array_replace($config['_settings']['selection'], ['publication_key' => $key, 'catalog_key' => $catalog->catalog_key, 'catalog_revision' => 1, 'catalog_sha256' => $manifest->catalog->sha256]);
				$db->beginTransaction();
				try {
					$current = $db->fetchOne('SELECT fields FROM shopinquiryform WHERE id = ? AND clientid = ? AND shopid = ? AND deleted = 0 FOR UPDATE', [$form['id'], $c['owner'], $siteId]);
					if($current !== $form['fields']) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
					$db->update('shopinquiryform', ['fields' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)], ['id = ?' => $form['id'], 'clientid = ?' => $c['owner'], 'shopid = ?' => $siteId]);
					$manifestBytes = Items_Service_TechnicalJson::encode($manifest);
					if(strlen($manifestBytes) > 1048576) throw new DomainException('ADMIN_BERGCOLD_STORAGE');
					$this->write($h, $manifestBytes); $db->commit();
				} catch(Throwable $e) { if($db->getConnection()->inTransaction()) $db->rollBack(); $this->write($h, $old); throw $e; }
			} finally { flock($h, LOCK_UN); fclose($h); }
		};
			if($enabled) (new Items_Service_TechnicalDataset())->withFileRevision($persist); else $persist();
		} finally { $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]); }
	}

	public function revoke(int $siteId, int $formId): void
	{
		$c = $this->context($siteId); $form = $this->form($c, $formId); $key = Shops_Model_FormConfig::decode($form['fields'])['_settings']['selection']['publication_key'] ?? '';
		$path = $this->manifestPath($c, $key); if(is_link($path) || !is_file($path)) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
		$h = fopen($path, 'r+'); if(!$h) throw new RuntimeException('ADMIN_BERGCOLD_STORAGE');
		try {
			if(!flock($h, LOCK_EX | LOCK_NB)) throw new DomainException('ADMIN_BERGCOLD_BUSY');
			$data = Items_Service_TechnicalJson::decode(stream_get_contents($h, 1048577));
			if((int)$data->ownerid !== $c['owner'] || (int)$data->siteid !== $siteId || $data->publication_key !== $key) throw new DomainException('ADMIN_BERGCOLD_PREVIEW_ERROR');
			$data->status = 'revoked'; $data->revision = (int)$data->revision + 1; $this->write($h, Items_Service_TechnicalJson::encode($data));
		} finally { flock($h, LOCK_UN); fclose($h); }
	}
}
