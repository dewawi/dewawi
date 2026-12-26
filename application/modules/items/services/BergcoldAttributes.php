<?php

class Items_Service_BergcoldAttributes
{
	public const DISCOVERY_LIMIT = 'BERGCOLD_DISCOVERY_LIMIT';
	private const OPT_IN_TITLE = 'Auslegungsverfahren';
	private const OPT_IN_KEY = 'auslegungsverfahren';
	private const OPT_IN_GROUP = 'Maschinenaufbau';
	// Attributes that only drive the technical selection; the website never shows them, by key or by title (trimmed,
	// case-insensitive).
	public const INTERNAL_TITLES = [self::OPT_IN_TITLE];
	public const INTERNAL_KEYS = [self::OPT_IN_KEY];
	// The attributes the sizing reads, as field => key (Items_Service_AttributeIdentity::field()): by key or by title.
	private const FIELDS = ['Verdichtermodell' => 'verdichtermodell', 'Verdichteranzahl' => 'verdichteranzahl', 'Kältekreisläufe' => 'kaeltekreislaeufe', 'Kältemittel' => 'kaeltemittel'];
	// Attribute and group titles the selection reads by their exact text (case aside): the import keeps them (PD-02 P1).
	public const EXACT_TITLES = [self::OPT_IN_TITLE, 'Verdichtermodell', 'Verdichteranzahl', 'Kältekreisläufe', 'Kältemittel'];
	public const EXACT_GROUP_TITLES = [self::OPT_IN_GROUP];
	private const STAGE = 'full';

	public function candidateCondition(): string
	{
		$fields = [self::OPT_IN_TITLE => self::OPT_IN_KEY] + array_diff_key(self::FIELDS, ['Kältemittel' => true]);
		return 'EXISTS (SELECT 1 FROM itematr a WHERE a.parentid = i.id AND a.clientid = i.clientid AND a.deleted = 0 AND '.Items_Service_AttributeIdentity::fieldWhere($fields).')';
	}

	// The attribute and group columns of the 1.3.0 schema. A snapshot and its check read exactly these, so a published hash
	// stays valid when a later release adds columns, such as key, data type and visibility (PD-02 P1).
	private const ATTRIBUTE_COLUMNS = ['id', 'parentid', 'itemid', 'masterid', 'atrsetid', 'sku', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'priceruleamount',
		'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku', 'ordering', 'clientid', 'created', 'createdby', 'modified', 'modifiedby', 'deleted'];
	private const GROUP_COLUMNS = ['id', 'parentid', 'title', 'image', 'description', 'ordering', 'clientid', 'created', 'createdby', 'modified', 'modifiedby', 'locked', 'lockedtime', 'deleted'];

	private static function columns(array $columns): string
	{
		return implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', $columns));
	}

	// Rows read with their key: the rows as a snapshot holds them (ATTRIBUTE_COLUMNS only, so the key never enters a hash)
	// and the keys by row id, which only tell which field a row is.
	private static function withoutKeys(array $rows): array
	{
		$keys = [];
		foreach($rows as $index => $row) { $keys[(int)$row['id']] = $row['attrkey']; unset($rows[$index]['attrkey']); }
		return [$rows, $keys];
	}

	private function snapshotHash(stdClass $snapshot): string
	{
		$object = json_decode(Items_Service_BergcoldSelection::encode((array)$snapshot), false, 32, JSON_THROW_ON_ERROR);
		return hash('sha256', Items_Service_TechnicalJson::encode($object));
	}

	// Authenticated preparation only: this exports evidence, never a website authorization.
	public function revisionCandidates(): array
	{
		$technical = new Items_Service_TechnicalDataset();
		return $technical->withBergcoldCatalog(function($owner) use ($technical) {
			$built = $this->build($owner, $technical); $compressors = $attributes = [];
			foreach($built['snapshots'] as $sku => $snapshot) {
				$compressor = $snapshot['compressor']; $compressors[$compressor['article']['id']] = $compressor['article'] + ['archive' => $compressor['archive']];
				unset($snapshot['compressor'], $snapshot['sha256']); $attributes[$sku] = $snapshot;
			}
			$this->checkActive($built['active']); ksort($compressors, SORT_NUMERIC);
			return ['ownerid' => $owner, 'attribute_sha256' => $this->snapshotHash((object)$attributes), 'compressors' => array_values($compressors), 'rejected' => $built['rejected']];
		});
	}

	// Preparation does not grant publication rights. An explicit selection keeps only currently usable machines; reasons stay listed.
	public function preparePublication(?array $machineSkus = null): array
	{
		$technical = new Items_Service_TechnicalDataset();
		return $technical->withBergcoldCatalog(function($owner) use ($technical, $machineSkus) {
			$built = $this->build($owner, $technical, $machineSkus);
			if($machineSkus !== null) {
				$built['catalog']->machines = array_values(array_filter($built['catalog']->machines, fn($m) => in_array($m->sku, $machineSkus, true)));
				$built['snapshots'] = array_intersect_key($built['snapshots'], array_flip($machineSkus));
				$built['rejected'] = array_values(array_filter($built['rejected'], fn($r) => in_array($r['sku'], $machineSkus, true)));
			}
			$records = []; $sources = [];
			foreach($built['snapshots'] as $sku => $snapshot) {
				$ref = $snapshot['compressor']['polynomial']; $key = $ref['dataset_key'].'@'.$ref['revision'];
				if(!isset($records[$key])) {
					$record = $technical->load('compressor_polynomial', $ref['dataset_key'], $ref['revision']);
					$row = $technical->getById('technicaldataset', $snapshot['compressor']['datasetid']);
					$reasons = [];
					if($row['status'] === 'withdrawn') $reasons[] = 'revision_withdrawn';
					if($record->data->operating_envelope === null) $reasons[] = 'operating_envelope_missing';
					if(($record->import_context->production_import_allowed ?? null) === false) $reasons[] = 'source_public_use_prohibited';
					$records[$key] = ['reasons' => $reasons, 'sources' => array_map(fn($source) => $source->sha256, array_merge([$record->source], $record->sources ?? []))];
				}
				if($records[$key]['reasons']) {
					$built['rejected'][] = ['sku' => $sku, 'stage_key' => self::STAGE, 'reasons' => $records[$key]['reasons']];
					if($machineSkus !== null) { unset($built['snapshots'][$sku]); $built['catalog']->machines = array_values(array_filter($built['catalog']->machines, fn($m) => $m->sku !== $sku)); continue; }
				}
				$sources = array_merge($sources, $records[$key]['sources']);
			}
			if($machineSkus !== null) $built['catalog']->source->sha256 = $this->snapshotHash((object)$built['snapshots']);
			$sources = array_values(array_unique(array_merge([$built['catalog']->source->sha256], $sources)));
			$this->checkActive($built['active']);
			$result = ['format' => 'dewawi-bergcold-attribute-catalog', 'format_version' => 1, 'catalog' => $built['catalog'], 'snapshots' => (object)$built['snapshots'], 'rejected' => $built['rejected'], 'required_source_sha256s' => $sources];
			if(strlen(Items_Service_BergcoldSelection::encode($result)) > 2097152) throw new RuntimeException('BERGCOLD publication snapshot exceeds limit');
			return $result;
		});
	}

	// Strict mode for publications whose old rights or legacy origin pin exact database rows and technical revisions.
	public function verifyPublishedSnapshots(array $snapshots, array $assignments, Shops_Service_BergcoldPublication $publication): array
	{
		$items = [];
		foreach($assignments as $assignment) {
			if(!isset($snapshots[$assignment->sku])) throw new DomainException('BERGCOLD_ATTRIBUTE_SNAPSHOT');
			try { $items[$assignment->sku] = $publication->machine($assignment); }
			catch(DomainException $e) { if($e->getCode() !== 404) throw $e; }
		}
		if(!$items) return [];
		[$attributes, $groupRows, $keys] = $this->publishedRows(array_values($items), $publication);
		$evidence = []; $articles = [];
		foreach($assignments as $assignment) if(isset($items[$assignment->sku])) {
			$item = $items[$assignment->sku];
			$evidence[$assignment->sku] = $this->verifyPublishedSnapshot($snapshots[$assignment->sku], $assignment, $publication, $item, $attributes[(int)$item['id']], $this->groups($attributes[(int)$item['id']], $groupRows, (int)$item['id']), $keys, $articles);
		}
		return $evidence;
	}

	// Current mode: the explicitly configured machines are resolved from current shop, attribute and active technical data.
	// A machine that is not currently usable is reported and skipped; publication, tenant and resource failures still abort.
	public function resolvePublished(array $itemIds, Shops_Service_BergcoldPublication $publication): array
	{
		$owner = $publication->owner(); $items = $rejected = [];
		foreach($itemIds as $id) {
			try { $items[] = $publication->currentMachine((int)$id); }
			catch(DomainException $e) { if($e->getCode() !== 404) throw $e; $rejected[] = ['itemid' => (int)$id, 'stage_key' => self::STAGE, 'reasons' => ['SELECTION_ITEM_UNAVAILABLE']]; }
		}
		[$attributes, $groupRows, $keys] = $items ? $this->publishedRows($items, $publication) : [[], [], []];
		$machines = $snapshots = $resolved = [];
		foreach($items as $item) {
			try {
				$list = $attributes[(int)$item['id']];
				$machine = $this->machine($owner, $item, $list, $keys, $this->groups($list, $groupRows, (int)$item['id']), fn($sku) => $this->publishedCompressor($sku, $publication), $resolved);
				$machines[] = $machine['assignment']; $snapshots[$item['sku']] = $machine['snapshot'];
			} catch(RuntimeException|InvalidArgumentException $e) {
				if($e instanceof PDOException) throw $e;
				$rejected[] = ['sku' => (string)$item['sku'], 'itemid' => (int)$item['id'], 'stage_key' => self::STAGE, 'reasons' => [$e->getMessage()]];
			}
		}
		$stored = $publication->catalog();
		return ['catalog' => $this->catalog($owner, $machines, $snapshots, $stored->catalog_key, $stored->revision), 'snapshots' => $snapshots, 'rejected' => $rejected, 'items' => array_column($items, null, 'sku')];
	}

	private function publishedRows(array $items, Shops_Service_BergcoldPublication $publication): array
	{
		$owner = $publication->owner(); $db = Zend_Db_Table::getDefaultAdapter(); $ids = array_values(array_unique(array_map(fn($item) => (int)$item['id'], $items)));
		$marks = implode(',', array_fill(0, count($ids), '?')); $parameters = array_merge($ids, [$owner]);
		// Snapshot attributes belong to their machine (itemid = parentid): lock them by equality on the itemid index, never by a
		// scan over other tenants' rows. Rows attached only through parentid can never match a snapshot and are found by a plain read.
		$rows = [];
		$columns = self::columns(array_merge(self::ATTRIBUTE_COLUMNS, ['attrkey']));
		foreach($ids as $id) $rows += $db->fetchAssoc('SELECT '.$columns.' FROM itematr WHERE itemid = ? AND clientid = ? AND deleted = 0'.$publication->lock(), [$id, $owner]);
		$rows += $db->fetchAssoc('SELECT '.$columns.' FROM itematr WHERE parentid IN ('.$marks.') AND (itemid IS NULL OR itemid <> parentid) AND clientid = ? AND deleted = 0', $parameters);
		ksort($rows, SORT_NUMERIC); [$rows, $keys] = self::withoutKeys($rows); $attributes = array_fill_keys($ids, []);
		foreach($rows as $attribute) if(isset($attributes[(int)$attribute['parentid']]) && count($attributes[(int)$attribute['parentid']]) < 257) $attributes[(int)$attribute['parentid']][] = $attribute;
		$groupIds = [];
		foreach($attributes as $list) foreach($list as $attribute) if((int)$attribute['atrsetid']) $groupIds[(int)$attribute['atrsetid']] = true;
		$groupRows = $groupIds ? $db->fetchAssoc('SELECT '.self::columns(self::GROUP_COLUMNS).' FROM itematrset WHERE id IN ('.implode(',', array_fill(0, count($groupIds), '?')).') AND clientid = ? AND deleted = 0'.$publication->lock(), array_merge(array_keys($groupIds), [$owner])) : [];
		return [$attributes, $groupRows, $keys];
	}

	private function groups(array $attributes, array $groupRows, int $itemId): array
	{
		$groups = [];
		foreach($attributes as $attribute) {
			$group = (int)$attribute['atrsetid'];
			if($group && !isset($groups[$group])) $groups[$group] = isset($groupRows[$group]) && (int)$groupRows[$group]['parentid'] === $itemId ? $groupRows[$group] : false;
		}
		return $groups;
	}

	private function verifyPublishedSnapshot(stdClass $snapshot, stdClass $assignment, Shops_Service_BergcoldPublication $publication, array $item, array $attributes, array $groups, array $keys, array &$articles): stdClass
	{
		$owner = $publication->owner();
		if(($snapshot->kind ?? null) !== 'database_itematr_snapshot_v1' || ($snapshot->ownerid ?? null) !== $owner || ($snapshot->machine->id ?? null) != $item['id']) throw new DomainException('BERGCOLD_ATTRIBUTE_BINDING');
		$expected = clone $snapshot; $hash = $expected->sha256 ?? ''; unset($expected->sha256);
		if(!is_string($hash) || !hash_equals($this->snapshotHash($expected), $hash)) throw new DomainException('BERGCOLD_ATTRIBUTE_SNAPSHOT');
		$current = clone $expected;
		$current->machine = (object)array_intersect_key($item, array_flip(['id', 'sku', 'manufacturersku', 'parentid']));
		$current->attributes = $attributes;
		$current->groups = (object)$groups;
		$fields = $this->snapshotFields($snapshot, $keys);
		if(!hash_equals($hash, $this->snapshotHash($current)) || Items_Service_TechnicalJson::encode($this->assignment((array)$snapshot->machine, (array)$snapshot->compressor, $fields, $hash)) !== Items_Service_TechnicalJson::encode($assignment)) throw new DomainException('BERGCOLD_ATTRIBUTE_SNAPSHOT_CHANGED');
		$compressor = $snapshot->compressor;
		$matched = $articles[$compressor->article->sku] ??= Items_Service_CsvImport::items(Zend_Db_Table::getDefaultAdapter(), $owner, [$compressor->article->sku], null, 'sku', $publication->lock());
		if(($fields['Verdichtermodell'] ?? null) !== $compressor->article->sku || ($matched[$compressor->article->sku]['id'] ?? null) != $compressor->article->id) throw new DomainException('BERGCOLD_ATTRIBUTE_COMPRESSOR');
		(new Items_Service_TechnicalFiles())->publishedActive($compressor->polynomial->dataset_key, $compressor->archive, $publication);
		if((Items_Service_DanfossPolynomial::CONDITION_SETS[$compressor->condition_set] ?? null) !== 'selected') throw new DomainException('BERGCOLD_ATTRIBUTE_CONDITION');
		if(($fields['Kältemittel'] ?? null) !== $compressor->refrigerant) throw new DomainException('BERGCOLD_ATTRIBUTE_REFRIGERANT');
		return $snapshot;
	}

	// The fields of a published snapshot, each row identified like fields() does by the key of the current row with its id;
	// the snapshot itself holds no keys.
	private function snapshotFields(stdClass $snapshot, array $keys): array
	{
		$fields = [];
		foreach($snapshot->attributes as $attribute) {
			$field = Items_Service_AttributeIdentity::field(['attrkey' => $keys[(int)$attribute->id] ?? null, 'title' => (string)$attribute->title], self::FIELDS);
			if($field !== null) $fields[$field] = trim((string)$attribute->description);
		}
		return $fields;
	}

	private function assignment(array $item, array $compressor, array $fields, string $hash): stdClass
	{
		$compressor = json_decode(Items_Service_BergcoldSelection::encode($compressor), true, 32, JSON_THROW_ON_ERROR);
		$instances = [];
		for($n = 1; $n <= (int)$fields['Verdichteranzahl']; $n++) $instances[] = (object)['instance_key' => 'compressor'.$n, 'sku' => $compressor['article']['sku'], 'manufacturersku' => $compressor['article']['manufacturersku'], 'polynomial' => (object)$compressor['polynomial'], 'condition_set' => $compressor['condition_set'], 'source_locator' => 'database:itematr snapshot '.$hash.' instance '.$n];
		return (object)['sku' => $item['sku'], 'manufacturersku' => $item['manufacturersku'], 'stage_key' => self::STAGE, 'source_locator' => 'database:itematr snapshot '.$hash, 'compressors' => $instances, 'circuit_count' => (int)$fields['Kältekreisläufe'], 'circuit_source_locator' => 'database:itematr Kältekreisläufe snapshot '.$hash];
	}

	// Explicit article IDs limit the comparison to those own, not deleted articles (listed in `items` by ID); others are absent.
	public function compare(array $values, ?callable $consume = null, ?array $itemIds = null): array
	{
		$technical = new Items_Service_TechnicalDataset();
		return $technical->withBergcoldCatalog(function($owner, $evaluate) use ($values, $consume, $technical, $itemIds) {
			$db = Zend_Db_Table::getDefaultAdapter();
			$items = $itemIds === null ? null : ($itemIds ? $db->fetchAssoc('SELECT id, sku, title FROM item WHERE clientid = ? AND deleted = 0 AND '.$db->quoteInto('id IN (?)', $itemIds).' ORDER BY id', [$owner]) : []);
			$skus = $items === null ? null : array_values(array_unique(array_filter(array_map('strval', array_column($items, 'sku')), fn($sku) => trim($sku) !== '')));
			$built = $this->build($owner, $technical, $skus); $core = new Items_Service_BergcoldSelection();
			$result = $core->compare($built['catalog'], $values, $evaluate);
			$result['rejected'] = array_merge($built['rejected'], $result['rejected']);
			if($items !== null) $result['items'] = $items;
			foreach($result['candidates'] as &$candidate) {
				$candidate['attribute_snapshot'] = $built['snapshots'][$candidate['machine']['sku']];
				$candidate = json_decode($core::encode($candidate), true, 32, JSON_THROW_ON_ERROR);
				unset($candidate['selection_sha256']); $candidate['selection_sha256'] = $core::digest($candidate);
				if(strlen($core::encode($candidate)) > $core::MAX_EVIDENCE_BYTES) throw new RuntimeException('BERGCOLD attribute evidence exceeds limit');
			}
			unset($candidate);
			if(strlen($core::encode($result)) > 2097152) throw new RuntimeException('BERGCOLD attribute comparison exceeds limit');
			$this->checkActive($built['active']);
			$out = $consume ? $consume($result) : $result;
			$this->checkActive($built['active']);
			return $out;
		});
	}

	private function checkActive(array $references): void
	{
		$files = new Items_Service_TechnicalFiles();
		foreach($references as $itemId => $ref) if($files->active($itemId) != $ref) throw new RuntimeException('BERGCOLD active compressor revision changed', 409);
	}

	// Own, not deleted articles that opted in to the internal sizing; one more than the limit, so the caller can tell an overflow.
	public function catalogIds(int $owner): array
	{
		return array_map('intval', Zend_Db_Table::getDefaultAdapter()->fetchCol('SELECT DISTINCT i.id FROM item i JOIN itematr a ON a.parentid = i.id AND a.clientid = i.clientid AND a.deleted = 0 JOIN itematrset g ON g.id = a.atrsetid AND g.parentid = i.id AND g.clientid = i.clientid AND g.deleted = 0 WHERE i.clientid = ? AND i.deleted = 0 AND '.Items_Service_AttributeIdentity::fieldWhere([self::OPT_IN_TITLE => self::OPT_IN_KEY]).' AND BINARY a.description = ? AND BINARY g.title = ? ORDER BY i.id LIMIT 101', [$owner, 'bergcold', self::OPT_IN_GROUP]));
	}

	private function build(int $owner, Items_Service_TechnicalDataset $technical, ?array $machineSkus = null): array
	{
		$db = Zend_Db_Table::getDefaultAdapter();
		// Explicit publication selection is resolved before discovery limits or archive reads.
		if($machineSkus !== null) {
			$ids = $machineSkus ? $db->fetchCol($db->select()->from('item', ['id'])->where('clientid = ?', $owner)->where('deleted = 0')->where('sku IN (?)', $machineSkus)->order('id')->limit(101)) : [];
		} else {
			$ids = $this->catalogIds($owner);
		}
		if(count($ids) > 100) throw new RuntimeException(self::DISCOVERY_LIMIT, 409);
		$machines = $snapshots = $rejected = $active = []; $resolved = [];
		foreach($ids as $id) {
			$item = $db->fetchRow('SELECT * FROM item WHERE id = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [(int)$id, $owner]);
			if(!$item) continue;
			try {
				if(trim((string)$item['sku']) === '' || trim((string)$item['manufacturersku']) === '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_ITEM');
				$matched = Items_Service_CsvImport::items($db, $owner, [$item['sku']]);
				if(($matched[$item['sku']]['id'] ?? null) !== $item['id']) throw new RuntimeException('BERGCOLD_ATTRIBUTE_ITEM');
				[$attributes, $keys] = self::withoutKeys($db->fetchAll('SELECT '.self::columns(array_merge(self::ATTRIBUTE_COLUMNS, ['attrkey'])).' FROM itematr WHERE parentid = ? AND clientid = ? AND deleted = 0 ORDER BY id LIMIT 257 FOR UPDATE', [(int)$id, $owner]));
				$groups = [];
				foreach($attributes as $attribute) {
					$group = (int)$attribute['atrsetid'];
					if($group && !isset($groups[$group])) $groups[$group] = $db->fetchRow('SELECT '.self::columns(self::GROUP_COLUMNS).' FROM itematrset WHERE id = ? AND parentid = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [$group, (int)$id, $owner]);
				}
				$machine = $this->machine($owner, $item, $attributes, $keys, $groups, fn($sku) => $this->compressor($owner, $sku, $technical), $resolved);
				$active[$machine['snapshot']['compressor']['article']['id']] = $machine['snapshot']['compressor']['archive'];
				$machines[] = $machine['assignment'];
				$snapshots[$item['sku']] = $machine['snapshot'];
			} catch(RuntimeException|InvalidArgumentException|DomainException $e) {
				$rejected[] = ['sku' => (string)$item['sku'], 'itemid' => (int)$id, 'stage_key' => self::STAGE, 'reasons' => [$e->getMessage()]];
			}
		}
		return ['catalog' => $this->catalog($owner, $machines, $snapshots), 'snapshots' => $snapshots, 'rejected' => $rejected, 'active' => $active];
	}

	private function catalog(int $owner, array $machines, array $snapshots, string $key = 'database:itematr:bergcold:full', int $revision = 1): stdClass
	{
		$catalog = (object)['format' => 'dewawi-bergcold-assignments', 'format_version' => 1, 'ownerid' => $owner, 'catalog_key' => $key, 'revision' => $revision, 'source' => (object)['filename' => 'database-itematr-snapshot.json', 'sha256' => $this->snapshotHash((object)$snapshots), 'locator' => 'Canonical database itematr snapshots and active technical references; not original CSV bytes'], 'machines' => $machines];
		return (new Items_Service_Bergcold())->catalog($catalog);
	}

	// One rule set for private preparation and public current data; a failure names the reason for this machine only.
	private function machine(int $owner, array $item, array $attributes, array $keys, array $groups, callable $compressor, array &$resolved): array
	{
		$fields = $this->fields($item, $attributes, $keys, $groups);
		$sku = $fields['Verdichtermodell'];
		if(!isset($resolved[$sku])) { try { $resolved[$sku] = $compressor($sku); } catch(RuntimeException|InvalidArgumentException $e) { $resolved[$sku] = $e; } }
		if($resolved[$sku] instanceof Throwable) throw $resolved[$sku];
		$data = $resolved[$sku];
		if($fields['Kältemittel'] !== $data['refrigerant']) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REFRIGERANT');
		$snapshot = ['kind' => 'database_itematr_snapshot_v1', 'ownerid' => $owner, 'machine' => array_intersect_key($item, array_flip(['id', 'sku', 'manufacturersku', 'parentid'])), 'attributes' => $attributes, 'groups' => $groups, 'compressor' => $data];
		if(strlen(Items_Service_BergcoldSelection::encode($snapshot)) > 32768) throw new RuntimeException('BERGCOLD_ATTRIBUTE_SIZE');
		// This digest describes the rows used as calculation evidence, not an imported CSV; it never gates a later calculation.
		$snapshot['sha256'] = $this->snapshotHash((object)$snapshot);
		return ['snapshot' => $snapshot, 'assignment' => $this->assignment($item, $data, $fields, $snapshot['sha256'])];
	}

	private function fields(array $item, array $attributes, array $keys, array $groups): array
	{
		$id = (int)$item['id'];
		if(trim((string)$item['sku']) === '' || trim((string)$item['manufacturersku']) === '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_ITEM');
		if(count($attributes) > 256 || strlen(Items_Service_BergcoldSelection::encode($attributes)) > 32768) throw new RuntimeException('BERGCOLD_ATTRIBUTE_SIZE');
		$fields = []; $seen = []; $optedIn = false;
		foreach($attributes as $attribute) {
			$title = trim((string)$attribute['title']); $group = (int)$attribute['atrsetid'];
			if($title === '' || (int)$attribute['itemid'] !== $id || !empty($attribute['masterid']) || ($attribute['sku'] !== null && $attribute['sku'] !== '' && $attribute['sku'] !== $item['sku'])) throw new RuntimeException('BERGCOLD_ATTRIBUTE_BINDING');
			if($group && empty($groups[$group])) throw new RuntimeException('BERGCOLD_ATTRIBUTE_BINDING');
			// The opt-in is found by its key or by its title; without the key only its exact title counts, never a variant.
			$attrkey = $keys[(int)$attribute['id']] ?? null; $byKey = $attrkey === self::OPT_IN_KEY;
			if($byKey || mb_strtolower($title, 'UTF-8') === mb_strtolower(self::OPT_IN_TITLE, 'UTF-8')) {
				if($optedIn || (!$byKey && $attribute['title'] !== self::OPT_IN_TITLE) || $attribute['description'] !== 'bergcold' || ($groups[$group]['title'] ?? null) !== self::OPT_IN_GROUP || (trim((string)$attribute['value']) !== '' && $attribute['value'] !== 'bergcold') || trim((string)$attribute['uom']) !== '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_OPT_IN');
				$optedIn = true;
			}
			$key = $group.':'.$title;
			if(isset($seen[$key])) throw new RuntimeException('BERGCOLD_ATTRIBUTE_DUPLICATE'); $seen[$key] = true;
			$field = Items_Service_AttributeIdentity::field(['attrkey' => $attrkey, 'title' => $title], self::FIELDS);
			if($field === null) continue;
			if(isset($fields[$field])) throw new RuntimeException('BERGCOLD_ATTRIBUTE_DUPLICATE');
			$value = trim((string)$attribute['description']);
			if($value === '' || (trim((string)$attribute['value']) !== '' && trim($attribute['value']) !== $value) || trim((string)$attribute['uom']) !== '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_VALUE');
			$fields[$field] = $value;
		}
		if(!$optedIn) throw new RuntimeException('BERGCOLD_ATTRIBUTE_OPT_IN');
		if(count($fields) !== count(self::FIELDS)) throw new RuntimeException('BERGCOLD_ATTRIBUTE_MISSING');
		foreach(['Verdichteranzahl', 'Kältekreisläufe'] as $field) if(!preg_match('/^[1-9][0-9]{0,2}$/D', $fields[$field]) || (int)$fields[$field] > 100) throw new RuntimeException('BERGCOLD_ATTRIBUTE_COUNT');
		if((int)$fields['Kältekreisläufe'] > (int)$fields['Verdichteranzahl']) throw new RuntimeException('BERGCOLD_ATTRIBUTE_COUNT');
		return $fields;
	}

	// Public counterpart of compressor(): the active archive of the named article, read through the publication's file budget.
	private function publishedCompressor(string $sku, Shops_Service_BergcoldPublication $publication): array
	{
		$owner = $publication->owner(); $db = Zend_Db_Table::getDefaultAdapter();
		$item = Items_Service_CsvImport::items($db, $owner, [$sku], null, 'sku', $publication->lock())[$sku] ?? null;
		if(!$item || $item['sku'] !== $sku || trim((string)$item['manufacturersku']) === '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_COMPRESSOR');
		$current = (new Items_Service_TechnicalFiles())->publishedCurrent($item, $publication);
		if(!$current) throw new RuntimeException('BERGCOLD_ATTRIBUTE_ACTIVE');
		[$ref, $archive] = $current; $selected = [];
		foreach($archive->datasets as $record) if((Items_Service_DanfossPolynomial::CONDITION_SETS[$record->data->condition_set ?? ''] ?? null) === 'selected') $selected[] = $record;
		if(count($selected) !== 1) throw new RuntimeException('BERGCOLD_ATTRIBUTE_CONDITION');
		$record = $selected[0];
		if($record->dataset_type !== 'compressor_polynomial' || $record->revision !== $ref->revision || $record->data->model !== $item['manufacturersku']) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REVISION');
		// Only an activated archive has its registered dataset; its integrity is verified again by the calculation itself.
		$row = $db->fetchRow('SELECT id, dataset_type, status, payload_json, payload_sha256 FROM technicaldataset WHERE clientid = ? AND dataset_key = ? AND revision = ?'.$publication->lock(), [$owner, $record->dataset_key, $ref->revision]);
		if(!$row || $row['dataset_type'] !== 'compressor_polynomial' || strlen($row['payload_json']) > 262144 || !hash_equals($row['payload_sha256'], hash('sha256', $row['payload_json']))) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REVISION');
		$registered = Items_Service_TechnicalJson::decode($row['payload_json'])->record ?? null;
		if(!isset($registered->file_ref) || (new Items_Service_TechnicalSchema())->fileReference($registered->file_ref) != $ref) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REVISION');
		if($row['status'] === 'withdrawn') throw new RuntimeException('revision_withdrawn');
		if($reason = $publication->recordReason($record)) throw new RuntimeException($reason);
		return ['article' => array_intersect_key($item, array_flip(['id', 'sku', 'manufacturersku'])), 'archive' => $ref, 'polynomial' => ['dataset_key' => $record->dataset_key, 'revision' => $ref->revision, 'sha256' => $row['payload_sha256']], 'datasetid' => (int)$row['id'], 'condition_set' => $record->data->condition_set, 'refrigerant' => $record->data->refrigerant, 'source' => $record->source];
	}

	private function compressor(int $owner, string $sku, Items_Service_TechnicalDataset $technical): array
	{
		$items = Items_Service_CsvImport::items(Zend_Db_Table::getDefaultAdapter(), $owner, [$sku]); $item = $items[$sku] ?? null;
		if(!$item || $item['sku'] !== $sku || trim((string)$item['manufacturersku']) === '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_COMPRESSOR');
		$files = new Items_Service_TechnicalFiles(); $ref = $files->active((int)$item['id']);
		if(!$ref) throw new RuntimeException('BERGCOLD_ATTRIBUTE_ACTIVE');
		$archive = $files->read($ref); $selected = [];
		foreach($archive->datasets as $record) if((Items_Service_DanfossPolynomial::CONDITION_SETS[$record->data->condition_set ?? ''] ?? null) === 'selected') $selected[] = $record;
		if(count($selected) !== 1) throw new RuntimeException('BERGCOLD_ATTRIBUTE_CONDITION');
		$record = $selected[0];
		if($record->dataset_type !== 'compressor_polynomial' || $record->revision !== $ref->revision || $record->data->model !== $item['manufacturersku']) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REVISION');
		$loaded = $technical->load('compressor_polynomial', $record->dataset_key, $ref->revision);
		if(($loaded->file_ref ?? null) != $ref || Items_Service_TechnicalJson::encode($loaded->data) !== Items_Service_TechnicalJson::encode($record->data)) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REVISION');
		$db = Zend_Db_Table::getDefaultAdapter();
		$row = $db->fetchRow('SELECT id, payload_sha256 FROM technicaldataset WHERE clientid = ? AND dataset_key = ? AND revision = ? FOR UPDATE', [$owner, $record->dataset_key, $ref->revision]);
		if(!$row) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REVISION');
		return ['article' => array_intersect_key($item, array_flip(['id', 'sku', 'manufacturersku'])), 'archive' => $ref, 'polynomial' => ['dataset_key' => $record->dataset_key, 'revision' => $ref->revision, 'sha256' => $row['payload_sha256']], 'datasetid' => (int)$row['id'], 'condition_set' => $record->data->condition_set, 'refrigerant' => $record->data->refrigerant, 'source' => $record->source];
	}
}
