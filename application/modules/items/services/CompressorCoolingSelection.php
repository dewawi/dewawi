<?php

// Method adapter: preserve the historical numerical, attribute and evidence contracts.
class Items_Service_CompressorCoolingSelection
{
	public function definition(): array
	{
		return ['id' => Items_Service_SelectionMethods::COOLING, 'version' => Items_Service_Bergcold::VERSION, 'product_type' => 'cooling_machine', 'requires_technical' => true,
			'parameters' => ['water_outlet_degC' => ['type' => 'number', 'unit' => 'degC', 'minimum_exclusive' => '-273.15', 'default' => [-10,25]],
				'ambient_degC' => ['type' => 'number', 'unit' => 'degC', 'minimum_exclusive' => '-273.15', 'default' => [-20,45]],
				'required_cooling_kW' => ['type' => 'number', 'unit' => 'kW', 'minimum_exclusive' => '0', 'default' => [0.1,1000]]],
			'required_fields' => ['model','cooling_capacity','deviation','compressor_count','stages','power_input','compressor_cop'],
			'optional_fields' => ['description','circuit_count','price'],
			// Customer explanations of the calculated values (translation keys); forms may replace them in their selection settings.
			'explanations' => ['cooling_capacity' => 'SELECTION_EXPLAIN_COOLING_CAPACITY','deviation' => 'SELECTION_EXPLAIN_RESERVE','power_input' => 'SELECTION_EXPLAIN_POWER_INPUT',
				'compressor_cop' => 'SELECTION_EXPLAIN_COMPRESSOR_COP','compressor_count' => 'SELECTION_EXPLAIN_COMPRESSOR_COUNT','circuit_count' => 'SELECTION_EXPLAIN_CIRCUIT_COUNT',
				'temperature_spread' => 'SELECTION_EXPLAIN_TEMPERATURE_SPREAD','volume_flow' => 'SELECTION_EXPLAIN_VOLUME_FLOW','differential_pressure' => 'SELECTION_EXPLAIN_DIFFERENTIAL_PRESSURE','bypass' => 'SELECTION_EXPLAIN_BYPASS','variable_speed_pump' => 'SELECTION_EXPLAIN_VARIABLE_SPEED_PUMP']];
	}

	public function candidateCondition(): string { return (new Items_Service_BergcoldAttributes())->candidateCondition(); }

	// Articles of the method's catalog (at most 100, one more on overflow), for suggestions of similar articles.
	public function catalogIds(int $owner): array { return (new Items_Service_BergcoldAttributes())->catalogIds($owner); }

	// Standard rating point of air-cooled chillers (EN 14511: water outlet 7 °C, outdoor air 35 °C); it only ranks similar machines.
	public const RATING_POINT = ['water_outlet_degC' => '7', 'ambient_degC' => '35'];

	// Comparison entries of explicit own articles at one point (`Items_Service_SelectionComparison`), with the same attribute,
	// curve, frost and operating limit rules as the internal sizing. Foreign, deleted and unknown IDs give the same neutral entry.
	public function comparison(array $ids, ?array $point): array
	{
		$values = $point ?? self::RATING_POINT; $stated = array_key_exists('required_cooling_kW', $values);
		// Without a stated demand any positive value serves the calculation; capacities do not depend on it.
		$input = Items_Service_BergcoldSelection::inputs($values + ['required_cooling_kW' => '1']);
		return (new Items_Service_BergcoldAttributes())->compare($values + ['required_cooling_kW' => '1'], function(array $result) use ($ids, $stated, $input) {
			$candidates = []; $rejected = [];
			foreach($result['candidates'] as $candidate) $candidates[(int)$candidate['machine']['id']] = $candidate;
			foreach($result['rejected'] as $entry) $rejected[$entry['sku']] = array_merge($rejected[$entry['sku']] ?? [], $entry['reasons']);
			$entries = [];
			foreach($ids as $id) {
				$item = $result['items'][$id] ?? null;
				if($item === null) { $entries[$id] = ['itemid' => $id, 'calculated' => false, 'reasons' => ['item_unavailable']]; continue; }
				$entry = ['itemid' => $id, 'sku' => (string)$item['sku'], 'title' => (string)$item['title']];
				if($candidate = $candidates[$id] ?? null) {
					$refrigerants = array_values(array_unique(array_map(fn($compressor) => $compressor['curve']['refrigerant'], $candidate['compressors'])));
					$entries[$id] = $entry + ['calculated' => true, 'cooling_capacity_kW' => $candidate['cooling_capacity_kW'], 'power_input_kW' => $candidate['power_input_kW'], 'compressor_cop' => $candidate['compressor_cop'],
						'properties' => ['refrigerant' => count($refrigerants) === 1 ? $refrigerants[0] : null, 'compressor_count' => $candidate['compressor_count'], 'circuit_count' => $candidate['circuit_count']], 'reasons' => []];
					continue;
				}
				$reasons = array_values(array_unique($rejected[$entry['sku']] ?? ['SELECTION_ITEM_UNAVAILABLE']));
				$limit = Items_Service_BergcoldSelection::limit($reasons);
				$entries[$id] = $entry + ['calculated' => false, 'limit' => in_array($limit, ['frost', 'operating_limits'], true) ? $limit : null, 'reasons' => $reasons];
			}
			if(!$stated) unset($input['required_cooling_kW']);
			return ['method_version' => Items_Service_Bergcold::VERSION, 'ranking' => $result['ranking'], 'inputs' => $input, 'demand_kW' => $stated ? (float)$input['required_cooling_kW'] : null, 'entries' => $entries];
		}, $ids);
	}
	public function prepare(array $skus): array { return (new Items_Service_BergcoldAttributes())->preparePublication($skus); }
	public function formSettings(array $steps, array $settings): array { return Shops_Model_FormConfig::bergcoldSettings($steps, $settings); }

	public function legacyBound(array $settings): bool { return ($settings['storage'] ?? null) !== 'database' && isset($settings['publication_key']); }

	public function bindings(stdClass $publication): array
	{
		$bindings = ['publication_key' => $publication->publication_key];
		if(isset($publication->catalog)) $bindings += ['catalog_key' => $publication->catalog->catalog_key,'catalog_revision' => $publication->catalog->revision,'catalog_sha256' => $publication->catalog->sha256];
		return $bindings;
	}

	public function parameters(array $config, array $settings): stdClass
	{
		$parameters = new stdClass();
		foreach($this->definition()['parameters'] as $name => $definition) $parameters->$name = (object)['min' => (string)$definition['default'][0], 'max' => (string)$definition['default'][1]];
		foreach(Shops_Model_FormConfig::normalize($config) as $fields) foreach($fields as $field) if($field['name'] === ($settings['capacity_field'] ?? null)) foreach(['min','max'] as $bound) if(isset($field['attribs'][$bound])) $parameters->required_cooling_kW->$bound = (string)$field['attribs'][$bound];
		return $parameters;
	}

	public function legacyOptions(int $shop, int $form): array
	{
		$old = (new Admin_Service_BergcoldPublication())->options($shop,$form);
		if($old['load_error']) throw new DomainException('SELECTION_LEGACY_STORAGE');
		$v = $old['values'];
		return ['values' => ['formid' => $form,'enabled' => $v['enabled'],'items' => $v['machines'],'parameters' => $v['ranges'],'output_fields' => $v['fields']], 'status' => $old['status'],'expiry' => $old['legacy_expiry']];
	}

	public function diagnosticKey(string $reason): string
	{
		$attributes = ['ITEM','SIZE','BINDING','DUPLICATE','VALUE','MISSING','COUNT','REFRIGERANT','COMPRESSOR','ACTIVE','CONDITION','REVISION','OPT_IN'];
		foreach($attributes as $key) if($reason === 'BERGCOLD_ATTRIBUTE_'.$key) return 'SELECTION_DIAG_'.$key;
		return ['operating_envelope_missing' => 'SELECTION_DIAG_ENVELOPE', 'revision_withdrawn' => 'SELECTION_DIAG_REVISION', 'source_public_use_prohibited' => 'SELECTION_DIAG_SOURCE', 'SELECTION_ITEM_UNAVAILABLE' => 'SELECTION_ITEM_UNAVAILABLE', 'SELECTION_UNAVAILABLE' => 'SELECTION_UNAVAILABLE'][$reason] ?? 'SELECTION_TECHNICAL';
	}

	public function diagnostics(array $rows, int $owner): array
	{
		$out = [];
		foreach(array_chunk($rows,Items_Service_SelectionCandidates::LIMIT) as $batch) {
			try {
				if((new Items_Service_TechnicalDataset())->fileContext(true)['owner'] !== $owner) throw new DomainException('Forbidden',403);
				$prepared = $this->prepare(array_column($batch,'sku'));
				$ready = array_column($prepared['catalog']->machines,null,'sku'); $rejected = array_column($prepared['rejected'],null,'sku');
				foreach($batch as $row) $out[$row['id']] = isset($ready[$row['sku']]) && !isset($rejected[$row['sku']]) ? ['state' => 'ready','reasons' => [],'snapshot_sha256' => $prepared['snapshots']->{$row['sku']}['sha256']] : ['state' => 'incomplete','reasons' => $rejected[$row['sku']]['reasons'] ?? ['SELECTION_TECHNICAL']];
			} catch(DomainException|RuntimeException|InvalidArgumentException $e) { foreach($batch as $row) $out[$row['id']] = ['state' => 'unchecked','reasons' => ['SELECTION_UNAVAILABLE']]; }
		}
		return $out;
	}

	// Saving needs one currently usable machine; the others stay configured and are offered again as soon as their data is complete.
	public function prepareSelection(array $rows): array
	{
		$prepared = $this->prepare(array_column($rows,'sku'));
		if(!$prepared['catalog']->machines) throw new DomainException('SELECTION_TECHNICAL');
		return $prepared;
	}

	// Only an imported legacy document is pinned to its former rows and revisions; regular configurations follow current data.
	public function needsRefresh(?stdClass $catalog, array $selected, array $diagnostics): bool
	{
		$hashes = []; foreach($catalog->snapshots ?? [] as $snapshot) $hashes[(int)$snapshot->machine->id] = $snapshot->sha256;
		foreach($selected as $item) if(!$item['available'] || ($diagnostics[$item['id']]['state'] ?? '') !== 'ready' || ($hashes[$item['id']] ?? '') !== ($diagnostics[$item['id']]['snapshot_sha256'] ?? null)) return true;
		return false;
	}

	// Keep both source files locked and unchanged through the authorized database transaction.
	public function withLegacy(array $context, array $settings, int $form, callable $consume): array
	{
		$owner = $context['owner']; $site = (int)$context['site']['id']; $handles = []; $hashes = [];
		$read = function(string $path, int $limit) use (&$handles,&$hashes): string {
			if(is_link($path) || !is_file($path) || !is_readable($path)) throw new DomainException('SELECTION_LEGACY_STORAGE');
			$handle = fopen($path,'r'); if(!$handle) throw new DomainException('SELECTION_LEGACY_STORAGE');
			$handles[] = $handle;
			if(!flock($handle,LOCK_SH | LOCK_NB)) throw new DomainException('SELECTION_BUSY');
			$bytes = stream_get_contents($handle,$limit+1);
			if($bytes === false || strlen($bytes) > $limit) throw new DomainException('SELECTION_SIZE');
			$hashes[$path] = hash('sha256',$bytes); return $bytes;
		};
		try {
			$path = Shops_Service_BergcoldPublication::directory('DEWAWI_BERGCOLD_PUBLICATION_DIR').'/'.$owner.'-'.$site.'-'.hash('sha256',$settings['publication_key']).'.json';
			$json = $read($path,1048576); $catalogJson = null;
			$parsed = Shops_Service_BergcoldPublication::inspect($settings,$owner,$site,$json,function($data) use ($read,&$catalogJson) {
				$path = Shops_Service_BergcoldPublication::directory('DEWAWI_BERGCOLD_CATALOG_DIR').'/'.$data->ownerid.'-'.hash('sha256',$data->catalog->catalog_key).'-r'.$data->catalog->revision.'.json';
				return $catalogJson = $read($path,2097152);
			});
			$data = $parsed['data'];
			if($data->format_version === 3) {
				$v = (new Items_Service_TechnicalSchema())->fields($data->configuration,['formid' => 'int','enabled' => 'number','machines' => 'list:int','categories' => 'list:int','fields' => 'list:text','ranges' => 'object']);
				if($v->formid !== $form || !in_array($v->enabled,['0','1'],true) || (int)$v->enabled !== (int)($data->status === 'published') || $v->categories) throw new DomainException('SELECTION_BINDING');
				$configuration = ['enabled' => (int)$v->enabled,'items' => $v->machines,'parameters' => $v->ranges,'output_fields' => $v->fields];
				$v->enabled = (int)$v->enabled; $v->ranges = Shops_Service_BergcoldPublication::ranges($v->ranges); $data->configuration = $v;
			} else {
				$fields = []; foreach($data->machines as $entry) $fields = array_merge($fields,$entry->output_fields);
				$configuration = ['enabled' => (int)($data->status === 'published'),'items' => array_column($data->machines,'itemid'),'parameters' => $data->input_ranges,'output_fields' => array_values(array_unique($fields))];
			}
			if($configuration['enabled']) {
				$published = array_column($data->machines,'itemid');
				if(array_diff($configuration['items'],$published) || array_diff($published,$configuration['items']) || Items_Service_TechnicalJson::encode($configuration['parameters']) !== Items_Service_TechnicalJson::encode($data->input_ranges)) throw new DomainException('SELECTION_BINDING');
				if($data->format_version === 3) foreach($data->machines as $entry) if(array_diff($entry->output_fields,$configuration['output_fields']) || array_diff($configuration['output_fields'],$entry->output_fields)) throw new DomainException('SELECTION_BINDING');
			}
			if($parsed['catalog']) $this->verifyLegacyTechnical($parsed,$owner);
			$assert = function() use (&$hashes) { foreach($hashes as $path => $hash) if(is_link($path) || !is_file($path) || !hash_equals($hash,hash_file('sha256',$path))) throw new DomainException('SELECTION_STALE'); };
			$assert();
			$document = $catalogJson === null ? null : json_decode($catalogJson,false,32,JSON_THROW_ON_ERROR); $this->checkSize($document,$data);
			return $consume(['configuration' => $configuration,'publication' => $data,'catalog' => $document,'manifest_sha256' => hash('sha256',$json),'catalog_file_sha256' => $catalogJson === null ? null : hash('sha256',$catalogJson),'validity' => ['valid_from' => str_replace(['T','Z'],[' ',''],$data->valid_from),'expires_at' => isset($data->expires_at) ? str_replace(['T','Z'],[' ',''],$data->expires_at) : null],'assertCurrent' => $assert]);
		} finally { foreach($handles as $handle) { flock($handle,LOCK_UN); fclose($handle); } }
	}

	private function verifyLegacyTechnical(array $parsed, int $owner): void
	{
		$db = Zend_Db_Table::getDefaultAdapter(); $data = $parsed['data']; $files = new Items_Service_TechnicalFiles(); $datasets = new Items_Service_TechnicalDataset(); $seen = [];
		$sources = $data->format_version === 3 ? $data->provenance->source_sha256s : $data->rights->source_sha256s;
		foreach($data->machines as $entry) {
			$item = $db->fetchRow('SELECT * FROM item WHERE id = ? AND clientid = ?',[$entry->itemid,$owner]);
			if(!$item || $item['sku'] !== $entry->sku || $item['manufacturersku'] !== $entry->manufacturersku) throw new DomainException('SELECTION_ITEMS');
		}
		if($data->format_version >= 2) {
			$current = $this->prepareSelection(array_map(fn($entry) => ['sku' => $entry->sku],$data->machines));
			foreach($data->machines as $entry) {
				$reference = (object)['machine_sku' => $entry->sku,'stage_key' => $entry->stage_key]; $core = new Items_Service_Bergcold();
				if(($parsed['snapshots'][$entry->sku]->sha256 ?? null) !== ($current['snapshots']->{$entry->sku}['sha256'] ?? null) || Items_Service_TechnicalJson::encode($core->assignment($parsed['catalog'],$reference)) !== Items_Service_TechnicalJson::encode($core->assignment($current['catalog'],$reference))) throw new DomainException('SELECTION_TECHNICAL');
			}
		}
		foreach($data->machines as $entry) {
			$machine = (new Items_Service_Bergcold())->assignment($parsed['catalog'],(object)['machine_sku' => $entry->sku,'stage_key' => $entry->stage_key]);
			foreach($machine->compressors as $compressor) {
				$ref = $compressor->polynomial; $key = json_encode([$ref->dataset_key,$ref->revision,$compressor->sku,$compressor->manufacturersku,$compressor->condition_set],JSON_THROW_ON_ERROR); if(isset($seen[$key])) continue; $seen[$key] = true;
				$row = $db->fetchRow('SELECT * FROM technicaldataset WHERE clientid = ? AND dataset_key = ? AND revision = ?',[$owner,$ref->dataset_key,$ref->revision]);
				if(!$row || $row['status'] === 'withdrawn' || $row['dataset_type'] !== 'compressor_polynomial' || !hash_equals($row['payload_sha256'],$ref->sha256)) throw new DomainException('SELECTION_TECHNICAL');
				$payload = $datasets->getById('technicaldataset',(int)$row['id']); $record = Items_Service_TechnicalJson::decode($payload['payload_json'])->record;
				if(isset($record->file_ref)) {
					if($files->active($record->file_ref->itemid) != $record->file_ref) throw new DomainException('SELECTION_TECHNICAL');
					$record = $files->dataset('compressor_polynomial',$ref->dataset_key,$record->file_ref);
				}
				$matched = Items_Service_CsvImport::items($db,$owner,[$compressor->sku]); $article = $matched[$compressor->sku] ?? null;
				if(!$article || $article['manufacturersku'] !== $compressor->manufacturersku || $record->data->model !== $article['manufacturersku'] || ($record->data->condition_set ?? null) !== $compressor->condition_set || (isset($record->file_ref) && (int)$record->file_ref->itemid !== (int)$article['id'])) throw new DomainException('SELECTION_TECHNICAL');
				if(($record->import_context->production_import_allowed ?? null) === false || ($record->data->operating_envelope ?? null) === null) throw new DomainException('SELECTION_TECHNICAL');
				foreach(array_merge([$record->source],$record->sources ?? []) as $source) if(!in_array($source->sha256,$sources,true)) throw new DomainException('SELECTION_TECHNICAL');
			}
		}
	}

	public function publication(array $scope, array $configuration, ?array $prepared, array $identity, int $revision, ?array $previous): array
	{
		$enabled = (bool)$configuration['enabled']; $document = $previous['payload']->catalog ?? null; $old = $previous['payload']->publication ?? null;
		$publication = (object)['format' => 'dewawi-bergcold-publication', 'format_version' => 3, 'publication_key' => $identity['legacy_publication_key'] ?? $identity['configuration_key'], 'revision' => max($revision, (int)($old->revision ?? 0)+1), 'ownerid' => $scope['clientid'], 'siteid' => $scope['shopid'], 'status' => $enabled ? 'published' : 'revoked', 'usage' => 'preliminary_compressor_estimate', 'valid_from' => gmdate('Y-m-d\TH:i:s\Z'), 'validity' => (object)['mode' => 'indefinite'], 'operator_decision' => (object)['kind' => 'operator_configuration', 'actorid' => $scope['actorid'], 'saved_at' => gmdate('Y-m-d\TH:i:s\Z')], 'configuration' => (object)['formid' => $scope['formid'], 'enabled' => (int)$enabled, 'machines' => $configuration['items'], 'categories' => [], 'fields' => $configuration['output_fields'], 'ranges' => $configuration['parameters']], 'input_ranges' => $configuration['parameters'], 'machines' => [], 'provenance' => (object)['source_sha256s' => []]];
		$publication->rights_records = $old->rights_records ?? [];
		if(isset($old->rights)) $publication->rights_records[] = $old->rights;
		if($enabled) {
			$document = (object)$prepared; $catalog = clone $document->catalog;
			$catalog->catalog_key = 'selection:'.substr(hash('sha256', $identity['configuration_key']),0,32).':r'.$revision; $catalog->revision = $revision; $document->catalog = $catalog;
			$catalog = (new Items_Service_Bergcold())->catalog($catalog);
			$publication->catalog = (object)['catalog_key' => $catalog->catalog_key, 'revision' => $catalog->revision, 'sha256' => hash('sha256', Items_Service_TechnicalJson::encode($catalog))];
			$publication->provenance->source_sha256s = $document->required_source_sha256s;
			foreach($catalog->machines as $machine) $publication->machines[] = (object)['sku' => $machine->sku, 'manufacturersku' => $machine->manufacturersku, 'stage_key' => $machine->stage_key, 'itemid' => (int)$document->snapshots->{$machine->sku}['machine']['id'], 'output_fields' => $configuration['output_fields']];
		} elseif($old) {
			foreach(['catalog','machines','provenance'] as $name) if(isset($old->$name)) $publication->$name = $old->$name;
		}
		$this->checkSize($document,$publication);
		return ['catalog' => $document, 'publication' => $publication];
	}

	private function checkSize(?stdClass $document, stdClass $publication): void
	{
		if(($document !== null && strlen(Items_Service_TechnicalJson::encode($document)) > 2097152) || strlen(Items_Service_TechnicalJson::encode($publication)) > 1048576) throw new DomainException('SELECTION_SIZE');
	}
}
