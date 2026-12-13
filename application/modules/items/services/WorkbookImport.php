<?php

class Items_Service_WorkbookImport
{
	const TABLES = ['item' => 'item', 'attribute' => 'itematr', 'option' => 'itemopt'];
	const IDENTITY = ['item' => 'sku', 'attribute' => 'sku', 'option' => 'parentsku'];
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
	// Every mapped area is checked even after errors elsewhere; checks needing unreliable data are skipped and reported.
	public function process(array $workbook, array $mapping, ?string $confirmation = null): array
	{
		$rows = (new Items_Service_ExcelImport())->rows($workbook, $mapping);
		$tables = array_values(array_unique(array_merge($this->items->importTables($rows['item']), ['itematr', 'itematrset', 'itemopt', 'itemoptset', 'media', 'category', 'shop', 'taxrate', 'currency', 'manufacturer', 'deliverytime', 'uom', 'warehouse'])));
		if(in_array('ebaylisting', $tables, true)) $tables[] = 'ebayaccount';
		return Items_Service_CsvImport::transaction($this->adapter, $this->clientId, $tables, function() use ($workbook, $mapping, $rows, $tables, $confirmation) {
			$state = $this->state($tables);
			$sheets = $checks = [];
			$rounded = [];
			foreach($mapping as $type => $name) {
				if($name === '') continue;
				$sheets[$type] = $workbook['sheets'][$name];
				$checks[$type] = ['validation' => (new Items_Service_ImportValidation())->defer(), 'skipped' => 0];
				$checks[$type]['validation']->setRows($rows[$type], self::IDENTITY[$type]);
				$byLine = array_column($rows[$type], null, '_line');
				foreach($sheets[$type]['errors'] as $error) $checks[$type]['validation']->add(($byLine[$error['line']] ?? ['_line' => $error['line']]) + [$error['field'] => ''], $error['field'], $error['reason'], ['cell' => $error['cell']]);
				$rows[$type] = $this->round($type, $name, $rows[$type], $sheets[$type]['numeric'], $rounded);
			}
			[$identities, $ambiguous] = $this->identities($rows);
			$reliable = $mapping['item'] === '' || $sheets['item']['identities'];
			$attributes = $items = $options = [];
			$aborted = false;
			try {
				// Attributes: references must be planned in this import or exist in the effective tenant.
				$attributeState = 'none'; $unreliable = [];
				if(isset($checks['attribute'])) {
					$check = $this->references('attribute', $rows['attribute'], $identities, $ambiguous, $reliable, $checks['attribute']);
					$attributes = $this->attributes->prepareImport($check, $identities, $checks['attribute']['validation']);
					// Unreadable attribute identities could belong to any item, so all incoming attribute values are unreliable.
					$attributeState = $sheets['attribute']['identities'] ? 'checked' : 'unknown';
					foreach($rows['attribute'] as $row) if(isset($identities[$row['sku']]) && $checks['attribute']['validation']->rowFailed($row)) $unreliable[$identities[$row['sku']]['id']] = true;
				}
				$attributeValues = [];
				foreach($attributes as $id => $list) if(!isset($unreliable[$id])) $attributeValues[$id] = array_column($list, 'description', 'title');
				if(isset($checks['item'])) {
					$bySku = []; $check = [];
					foreach($identities as $sku => $item) if(isset($attributeValues[$item['id']])) $bySku[$sku] = $attributeValues[$item['id']];
					foreach($rows['item'] as $row) {
						if($row['sku'] === 'FORM_CALC') {
							$checks['item']['validation']->add($row, 'sku', 'reserved_sku');
							$checks['item']['validation']->checked($row);
						} elseif(empty($row['_invalid']) && $this->dependent($row, array_keys($row), $attributeState === 'unknown' || isset($unreliable[$identities[$row['sku']]['id'] ?? 0]))) $checks['item']['skipped']++;
						else $check[] = $row;
					}
					$items = $this->items->prepareImport($check, $bySku, $checks['item']['validation']);
				}
				// New parents without incoming attributes have an explicitly empty placeholder set.
				foreach($identities as $item) if($item['id'] < 0 && !isset($attributeValues[$item['id']]) && !isset($unreliable[$item['id']])) $attributeValues[$item['id']] = [];
				if(isset($checks['option'])) {
					$check = [];
					foreach($this->references('option', $rows['option'], $identities, $ambiguous, $reliable, $checks['option']) as $row) {
						if(empty($row['_invalid']) && $this->dependent($row, ['sku'], $attributeState === 'unknown' || isset($unreliable[$identities[$row['parentsku']]['id'] ?? 0]))) $checks['option']['skipped']++;
						else $check[] = $row;
					}
					$options = $this->options->prepareImport($check, $identities, $attributeValues, $checks['option']['validation']);
				}
			} catch(Items_Service_ImportValidation $e) {
				// A resource limit stops all further checks; the remaining areas are reported as unchecked.
				$aborted = true;
			}
			$report = new Items_Service_ImportValidation();
			foreach($checks as $type => $check) {
				$sheet = $sheets[$type];
				$report->sheet($type, $mapping[$type], $check['validation'], $sheet['total'], $aborted && $check['validation']->report()['checked'] < $sheet['total'] ? $sheet['total'] - $check['validation']->report()['checked'] : $check['skipped'], (int)$sheet['header'], $type === 'option' ? array_column($rows['option'], 'parentsku', '_line') : []);
			}
			$result = $report->report();
			if($result['errorCount'] || !$result['complete']) throw $report;
			$summary = $this->summary($items, $attributes, $options);
			// Hash the normalized scope as well as the exact upload and the complete locked input state.
			$fingerprint = hash('sha256', serialize([$this->clientId, $workbook['sha256'], $mapping, $rows, $rounded, $state, $this->mediaState($items), $items, $attributes, $options, $summary]));
			if($confirmation !== null) {
				if(!hash_equals($fingerprint, $confirmation)) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
				$created = [];
				$this->items->saveImport($items, $rows['item'], $created);
				$resolved = [];
				foreach($identities as $item) if($item['id'] < 0) $resolved[$item['id']] = $created[$item['sku']];
				$this->attributes->saveImport($attributes, $resolved);
				$this->options->saveImport($options, $resolved);
			}
			return ['summary' => $summary, 'rounded' => $rounded, 'fingerprint' => $fingerprint, 'saved' => $confirmation !== null];
		});
	}

	// Numeric cells of decimal columns are rounded to the column scale after formula evaluation; text and identities stay unchanged.
	private function round(string $type, string $sheet, array $rows, array $numeric, array &$rounded): array
	{
		if(!$numeric) return $rows;
		$scales = [];
		foreach(Items_Service_CsvImport::columns($this->adapter, self::TABLES[$type]) as $field => $column) if(preg_match('/^decimal\(\d+,(\d+)\)/', $column['COLUMN_TYPE'], $match)) $scales[$field] = (int)$match[1];
		foreach($rows as $index => $row) {
			if(!empty($row['_invalid'])) continue;
			foreach($numeric[$row['_line']] ?? [] as $field => $true) {
				if(!isset($scales[$field])) continue;
				$value = Items_Service_ExcelImport::round($row[$field], $scales[$field]);
				if($value === $row[$field]) continue;
				$rounded[] = ['sheet' => $sheet, 'line' => $row['_line'], 'identifier' => $row[self::IDENTITY[$type]], 'field' => $field, 'scale' => $scales[$field], 'original' => $row[$field], 'value' => $value];
				$rows[$index][$field] = $value;
			}
		}
		return $rows;
	}

	// Rows whose item reference cannot be decided reliably are skipped instead of reported as unknown.
	private function references(string $type, array $rows, array $identities, array $ambiguous, bool $reliable, array &$check): array
	{
		$field = self::IDENTITY[$type];
		$result = [];
		foreach($rows as $row) {
			$sku = $row[$field];
			if(empty($row['_invalid']) && isset($ambiguous[$sku])) {
				$check['validation']->add($row, $field, 'ambiguous_sku');
				$check['validation']->checked($row);
			} elseif(empty($row['_invalid']) && !$reliable && trim($sku) !== '' && $sku !== 'FORM_CALC' && !isset($identities[$sku])) $check['skipped']++;
			else $result[] = $row;
		}
		return $result;
	}

	// Placeholders other than the row's own columns need attribute values; unreliable values must not be guessed.
	private function dependent(array $row, array $own, bool $unreliable): bool
	{
		if(!$unreliable) return false;
		$map = [];
		foreach($own as $key) $map['#'.$key.'#'] = '';
		foreach($row as $field => $value) if(is_string($value) && $field !== '_line' && preg_match('/#[^#]+#/', strtr($value, $map))) return true;
		return false;
	}

	private function identities(array $rows): array
	{
		$skus = [];
		foreach(self::IDENTITY as $type => $field) $skus = array_merge($skus, array_column($rows[$type], $field));
		$skus = array_values(array_filter(array_unique($skus), static fn($sku) => trim($sku) !== '' && $sku !== 'FORM_CALC'));
		$probe = new Items_Service_ImportValidation();
		$items = Items_Service_CsvImport::items($this->adapter, $this->clientId, $skus, $probe);
		$ambiguous = array_fill_keys($probe->ambiguousSkus(), true);
		$keys = Items_Service_CsvImport::skuKeys($this->adapter, $skus);
		$new = []; $id = 0;
		foreach($rows['item'] as $row) {
			$sku = $row['sku'];
			if(trim($sku) === '' || $sku === 'FORM_CALC' || isset($items[$sku]) || isset($ambiguous[$sku]) || isset($new[$keys[$sku]])) continue;
			$new[$keys[$sku]] = ['id' => --$id, 'sku' => $sku];
		}
		foreach($skus as $sku) if(!isset($items[$sku]) && isset($new[$keys[$sku]])) $items[$sku] = $new[$keys[$sku]];
		return [$items, $ambiguous];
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
