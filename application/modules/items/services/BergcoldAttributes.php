<?php

class Items_Service_BergcoldAttributes
{
	private const FIELDS = ['Verdichtermodell', 'Verdichteranzahl', 'Kältekreisläufe', 'Kältemittel'];
	private const STAGE = 'full';

	private function snapshotHash(stdClass $snapshot): string
	{
		$object = json_decode(Items_Service_BergcoldSelection::encode((array)$snapshot), false, 32, JSON_THROW_ON_ERROR);
		return hash('sha256', Items_Service_TechnicalJson::encode($object));
	}

	public function compare(array $values, ?callable $consume = null): array
	{
		$technical = new Items_Service_TechnicalDataset();
		return $technical->withBergcoldCatalog(function($owner, $evaluate) use ($values, $consume, $technical) {
			$built = $this->build($owner, $technical); $core = new Items_Service_BergcoldSelection();
			$result = $core->compare($built['catalog'], $values, $evaluate);
			$result['rejected'] = array_merge($built['rejected'], $result['rejected']);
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

	private function build(int $owner, Items_Service_TechnicalDataset $technical): array
	{
		$db = Zend_Db_Table::getDefaultAdapter();
		// Assignment attributes identify candidates; refrigerant alone also occurs on components.
		$ids = $db->fetchCol('SELECT DISTINCT parentid FROM itematr WHERE clientid = ? AND deleted = 0 AND title IN (?, ?, ?) ORDER BY parentid LIMIT 101', [$owner, ...array_slice(self::FIELDS, 0, 3)]);
		if(count($ids) > 100) throw new RuntimeException('BERGCOLD attribute scan exceeds limit');
		$machines = $snapshots = $rejected = $active = []; $resolved = [];
		foreach($ids as $id) {
			$item = $db->fetchRow('SELECT * FROM item WHERE id = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [(int)$id, $owner]);
			if(!$item) { $rejected[] = ['sku' => '', 'itemid' => (int)$id, 'stage_key' => self::STAGE, 'reasons' => ['BERGCOLD_ATTRIBUTE_ITEM']]; continue; }
			try {
				if(trim((string)$item['sku']) === '' || trim((string)$item['manufacturersku']) === '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_ITEM');
				$matched = Items_Service_CsvImport::items($db, $owner, [$item['sku']]);
				if(($matched[$item['sku']]['id'] ?? null) !== $item['id']) throw new RuntimeException('BERGCOLD_ATTRIBUTE_ITEM');
				$attributes = $db->fetchAll('SELECT * FROM itematr WHERE parentid = ? AND clientid = ? AND deleted = 0 ORDER BY id LIMIT 257 FOR UPDATE', [(int)$id, $owner]);
				if(count($attributes) > 256 || strlen(Items_Service_BergcoldSelection::encode($attributes)) > 32768) throw new RuntimeException('BERGCOLD_ATTRIBUTE_SIZE');
				$fields = []; $groups = []; $seen = [];
				foreach($attributes as $attribute) {
					$title = trim((string)$attribute['title']); $group = (int)$attribute['atrsetid'];
					if($title === '' || (int)$attribute['itemid'] !== (int)$id || !empty($attribute['masterid']) || ($attribute['sku'] !== null && $attribute['sku'] !== '' && $attribute['sku'] !== $item['sku'])) throw new RuntimeException('BERGCOLD_ATTRIBUTE_BINDING');
					if($group && !isset($groups[$group])) {
						$groups[$group] = $db->fetchRow('SELECT * FROM itematrset WHERE id = ? AND parentid = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [$group, (int)$id, $owner]);
						if(!$groups[$group]) throw new RuntimeException('BERGCOLD_ATTRIBUTE_BINDING');
					}
					$key = $group.':'.$title;
					if(isset($seen[$key])) throw new RuntimeException('BERGCOLD_ATTRIBUTE_DUPLICATE'); $seen[$key] = true;
					if(!in_array($title, self::FIELDS, true)) continue;
					if(isset($fields[$title])) throw new RuntimeException('BERGCOLD_ATTRIBUTE_DUPLICATE');
					$value = trim((string)$attribute['description']);
					if($value === '' || (trim((string)$attribute['value']) !== '' && trim($attribute['value']) !== $value) || trim((string)$attribute['uom']) !== '') throw new RuntimeException('BERGCOLD_ATTRIBUTE_VALUE');
					$fields[$title] = $value;
				}
				if(count($fields) !== count(self::FIELDS)) throw new RuntimeException('BERGCOLD_ATTRIBUTE_MISSING');
				foreach(['Verdichteranzahl', 'Kältekreisläufe'] as $field) if(!preg_match('/^[1-9][0-9]{0,2}$/D', $fields[$field]) || (int)$fields[$field] > 100) throw new RuntimeException('BERGCOLD_ATTRIBUTE_COUNT');
				$count = (int)$fields['Verdichteranzahl']; $circuits = (int)$fields['Kältekreisläufe'];
				if($circuits > $count) throw new RuntimeException('BERGCOLD_ATTRIBUTE_COUNT');
				$sku = $fields['Verdichtermodell'];
				if(!isset($resolved[$sku])) $resolved[$sku] = $this->compressor($owner, $sku, $technical);
				$compressor = $resolved[$sku];
				if($fields['Kältemittel'] !== $compressor['refrigerant']) throw new RuntimeException('BERGCOLD_ATTRIBUTE_REFRIGERANT');
				$active[$compressor['article']['id']] = $compressor['archive'];
				$snapshot = ['kind' => 'database_itematr_snapshot_v1', 'ownerid' => $owner, 'machine' => array_intersect_key($item, array_flip(['id', 'sku', 'manufacturersku', 'parentid'])), 'attributes' => $attributes, 'groups' => $groups, 'compressor' => $compressor];
				if(strlen(Items_Service_BergcoldSelection::encode($snapshot)) > 32768) throw new RuntimeException('BERGCOLD_ATTRIBUTE_SIZE');
				// This digest describes database rows and pinned technical references, not an imported CSV.
				$snapshot['sha256'] = $this->snapshotHash((object)$snapshot);
				$instances = [];
				for($n = 1; $n <= $count; $n++) $instances[] = (object)['instance_key' => 'compressor'.$n, 'sku' => $compressor['article']['sku'], 'manufacturersku' => $compressor['article']['manufacturersku'], 'polynomial' => (object)$compressor['polynomial'], 'condition_set' => $compressor['condition_set'], 'source_locator' => 'database:itematr snapshot '.$snapshot['sha256'].' instance '.$n];
				$machines[] = (object)['sku' => $item['sku'], 'manufacturersku' => $item['manufacturersku'], 'stage_key' => self::STAGE, 'source_locator' => 'database:itematr snapshot '.$snapshot['sha256'], 'compressors' => $instances, 'circuit_count' => $circuits, 'circuit_source_locator' => 'database:itematr Kältekreisläufe snapshot '.$snapshot['sha256']];
				$snapshots[$item['sku']] = $snapshot;
			} catch(RuntimeException|InvalidArgumentException|DomainException $e) {
				$rejected[] = ['sku' => (string)$item['sku'], 'itemid' => (int)$id, 'stage_key' => self::STAGE, 'reasons' => [$e->getMessage()]];
			}
		}
		$hash = $this->snapshotHash((object)$snapshots);
		$catalog = (object)['format' => 'dewawi-bergcold-assignments', 'format_version' => 1, 'ownerid' => $owner, 'catalog_key' => 'database:itematr:bergcold:full', 'revision' => 1, 'source' => (object)['filename' => 'database-itematr-snapshot.json', 'sha256' => $hash, 'locator' => 'Canonical database itematr snapshots and active technical references; not original CSV bytes'], 'machines' => $machines];
		return ['catalog' => (new Items_Service_Bergcold())->catalog($catalog), 'snapshots' => $snapshots, 'rejected' => $rejected, 'active' => $active];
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
