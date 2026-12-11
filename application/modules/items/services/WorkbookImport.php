<?php

class Items_Service_WorkbookImport
{
	private $adapter;
	private int $clientId;
	private Items_Model_DbTable_Item $items;
	private Items_Model_DbTable_Itematr $attributes;
	private Items_Model_DbTable_Itemopt $options;

	public function __construct()
	{
		$this->items = new Items_Model_DbTable_Item();
		$this->adapter = $this->items->getAdapter();
		$this->clientId = $this->items->getClientId();
		$this->attributes = (new Items_Model_DbTable_Itematr(['db' => $this->adapter]))->setClientId($this->clientId);
		$this->options = (new Items_Model_DbTable_Itemopt(['db' => $this->adapter]))->setClientId($this->clientId);
	}

	// A preview only prepares plans and reads locked state; it never executes a write/rollback simulation.
	public function process(array $workbook, array $mapping, ?string $confirmation = null): array
	{
		$rows = (new Items_Service_ExcelImport())->rows($workbook, $mapping);
		$tables = array_values(array_unique(array_merge($this->items->importTables($rows['item']), ['itematr', 'itematrset', 'itemopt', 'itemoptset', 'media', 'category', 'shop', 'taxrate', 'currency', 'manufacturer', 'deliverytime', 'uom', 'warehouse'])));
		if(in_array('ebaylisting', $tables, true)) $tables[] = 'ebayaccount';
		return Items_Service_CsvImport::transaction($this->adapter, $this->clientId, $tables, function() use ($workbook, $mapping, $rows, $tables, $confirmation) {
			$state = $this->state($tables);
			$identities = $this->identities($rows);
			$attributes = $this->prepare($mapping['attribute'], fn() => $rows['attribute'] ? $this->attributes->prepareImport($rows['attribute'], $identities) : []);
			$attributeValues = [];
			foreach($attributes as $id => $list) $attributeValues[$id] = array_column($list, 'description', 'title');
			$bySku = [];
			foreach($identities as $sku => $item) if(isset($attributeValues[$item['id']])) $bySku[$sku] = $attributeValues[$item['id']];
			$items = $this->prepare($mapping['item'], fn() => $this->items->prepareImport($rows['item'], $bySku));
			// New parents without incoming attributes have an explicitly empty placeholder set.
			foreach($identities as $item) if($item['id'] < 0 && !isset($attributeValues[$item['id']])) $attributeValues[$item['id']] = [];
			$options = $this->prepare($mapping['option'], fn() => $rows['option'] ? $this->options->prepareImport($rows['option'], $identities, $attributeValues) : []);
			$summary = $this->summary($items, $attributes, $options);
			// Hash the normalized scope as well as the exact upload and the complete locked input state.
			$fingerprint = hash('sha256', serialize([$this->clientId, $workbook['sha256'], $mapping, $rows, $state, $this->mediaState($items), $items, $attributes, $options, $summary]));
			if($confirmation !== null) {
				if(!hash_equals($fingerprint, $confirmation)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
				$created = [];
				$this->items->saveImport($items, $rows['item'], $created);
				$resolved = [];
				foreach($identities as $item) if($item['id'] < 0) $resolved[$item['id']] = $created[$item['sku']];
				$this->attributes->saveImport($attributes, $resolved);
				$this->options->saveImport($options, $resolved);
			}
			return ['summary' => $summary, 'fingerprint' => $fingerprint, 'saved' => $confirmation !== null];
		});
	}

	private function prepare(string $sheet, callable $prepare): array
	{
		try { return $prepare(); }
		catch(Items_Service_ImportValidation $e) { $e->worksheet($sheet); throw $e; }
		catch(InvalidArgumentException $e) { throw new InvalidArgumentException($sheet.': '.$e->getMessage(), 0, $e); }
	}

	private function identities(array $rows): array
	{
		$skus = array_values(array_unique(array_merge(array_column($rows['item'], 'sku'), array_column($rows['attribute'], 'sku'), array_column($rows['option'], 'parentsku'))));
		$skus = array_values(array_filter($skus, static fn($sku) => $sku !== 'FORM_CALC'));
		$items = Items_Service_CsvImport::items($this->adapter, $this->clientId, $skus);
		$keys = Items_Service_CsvImport::skuKeys($this->adapter, $skus);
		$new = []; $id = 0;
		foreach($rows['item'] as $row) {
			$sku = $row['sku'];
			if($sku === 'FORM_CALC') throw new InvalidArgumentException('ITEMS_EXCEL_RESERVED_SKU');
			if(!isset($items[$sku]) && !isset($new[$keys[$sku]])) $new[$keys[$sku]] = ['id' => --$id, 'sku' => $sku];
		}
		foreach($skus as $sku) if(!isset($items[$sku]) && isset($new[$keys[$sku]])) $items[$sku] = $new[$keys[$sku]];
		return $items;
	}

	private function state(array $writeTables): string
	{
		$tables = $writeTables;
		sort($tables);
		$hash = hash_init('sha256');
		foreach($tables as $table) {
			hash_update($hash, $table);
			$stmt = $this->adapter->query('SELECT * FROM '.$this->adapter->quoteIdentifier($table).' WHERE clientid = ? ORDER BY id FOR UPDATE', [$this->clientId]);
			while($row = $stmt->fetch()) hash_update($hash, serialize($row));
			$stmt->closeCursor();
		}
		return hash_final($hash);
	}

	private function mediaState(array $items): array
	{
		$client = (string)$this->clientId;
		$base = realpath(BASE_PATH).'/media/'.$client[0].'/'.(strlen($client) > 1 ? $client[1] : '0').'/'.$client;
		$files = [];
		foreach($items as [$item, $data, $media]) foreach($media as $type => $entries) foreach($entries as $entry) {
			$path = $base.($type === 'image' ? '/images/' : '/downloads/').$entry['url'];
			if(isset($files[$path])) continue;
			$hash = hash_file('sha256', $path);
			if($hash === false) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
			$files[$path] = $hash;
		}
		return $files;
	}

	private function summary(array $items, array $attributes, array $options): array
	{
		$result = ['newItems' => 0, 'updatedItems' => 0, 'attributes' => array_sum(array_map('count', $attributes)), 'options' => array_sum(array_map('count', $options)), 'attributeLists' => count($attributes), 'optionLists' => count($options), 'oldAttributes' => 0, 'oldAttributeGroups' => 0, 'removedOptions' => 0, 'removedOptionGroups' => 0, 'imageLists' => 0, 'oldImages' => 0, 'downloadLists' => 0, 'oldDownloads' => 0];
		foreach($items as [$item, $data, $media]) {
			$result[$item ? 'updatedItems' : 'newItems']++;
			foreach($media as $type => $entries) {
				$result[$type === 'image' ? 'imageLists' : 'downloadLists']++;
				if($item) $result[$type === 'image' ? 'oldImages' : 'oldDownloads'] += (int)$this->adapter->fetchOne('SELECT COUNT(*) FROM media WHERE parentid = ? AND clientid = ? AND module = ? AND controller = ? AND type = ? AND deleted = 0', [$item['id'], $this->clientId, 'items', 'item', $type]);
			}
		}
		foreach($attributes as $id => $list) {
			if($id < 0) continue;
			$result['oldAttributes'] += (int)$this->adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE parentid = ? AND clientid = ? AND deleted = 0'.($id === 0 ? " AND sku = 'FORM_CALC'" : ''), [$id, $this->clientId]);
			if($id > 0) $result['oldAttributeGroups'] += (int)$this->adapter->fetchOne('SELECT COUNT(*) FROM itematrset WHERE parentid = ? AND clientid = ? AND deleted = 0', [$id, $this->clientId]);
		}
		$plan = $this->options->previewImport($options);
		$result['removedOptions'] = $plan['removed'];
		$result['removedOptionGroups'] = $plan['removedGroups'];
		return $result;
	}
}
