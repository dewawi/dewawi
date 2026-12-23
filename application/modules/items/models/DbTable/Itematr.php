<?php

class Items_Model_DbTable_Itematr extends DEEC_Model_DbTable_Position
{
	protected $_name = 'itematr';

	protected string $setField = 'atrsetid';

	// Stored attribute values an import writes; columns missing in the import are stored as NULL.
	const IMPORT_FIELDS = ['sku', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku'];

	public function importCsv($stream, string $separator = ',', string $enclosure = '"', ?Items_Service_ImportValidation $validation = null): array
	{
		$validation = $validation ?? new Items_Service_ImportValidation();
		$rows = Items_Service_CsvImport::read($stream, $separator, $enclosure, ['sku', 'title'], $validation);
		return Items_Service_CsvImport::transaction($this->getAdapter(), $this->getClientId(), ['itematr', 'itematrset'], function() use ($rows, $validation) {
			return $this->saveImport($this->prepareImport($rows, null, $validation));
		});
	}

	public function prepareImport(array $rows, ?array $items = null, ?Items_Service_ImportValidation $validation = null): array
	{
		$validation = $validation ?? new Items_Service_ImportValidation();
		$validation->setRows($rows);
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$map = [];
		foreach($rows as $row) if(empty($row['_invalid'])) { $map = $row; break; }
		$columns = $adapter->fetchAssoc("SELECT COLUMN_NAME, CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itematr'");
		$columns['set'] = $adapter->fetchRow("SELECT CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itematrset' AND COLUMN_NAME = 'title'");
		$currencies = isset($map['currency']) ? Items_Service_CsvImport::references($adapter, $clientId, 'currency') : [];
		$manufacturers = isset($map['manufacturerid']) ? array_column(Items_Service_CsvImport::references($adapter, $clientId, 'manufacturer'), 'id') : [];
		$attributes = [];
		$items = $items ?? Items_Service_CsvImport::items($adapter, $clientId, array_values(array_filter(array_column($rows, 'sku'), static fn($sku) => $sku !== 'FORM_CALC')), $validation);
		$current = [];
		$seen = [];
		foreach($rows as $row) {
			$validation->resources();
			if(!empty($row['_invalid'])) { $validation->checked($row); continue; }
			$source = $row;
			$identityField = 'sku';
			if(!$validation->required($row, $identityField) || $validation->failed($row, $identityField)) { $validation->checked($row); continue; }
			$line = $row['_line'];
			try {
				$row = array_intersect_key($row, array_flip(array_merge(self::IMPORT_FIELDS, ['set', 'dewawidiscount'])));
				if($row['sku'] === 'FORM_CALC' && (!array_key_exists('value', $row) || !array_key_exists('description', $row))) throw new Items_Service_ImportValueError('Missing FORM_CALC value or description', 'formcalc', 'value');
				$sku = $row['sku'];
				$itemId = 0;
				if($sku !== 'FORM_CALC') {
					if(empty($items[$sku])) throw new Items_Service_ImportValueError('CSV row '.$line.': unknown item SKU', 'reference_missing', 'sku');
					$itemId = (int)$items[$sku]['id'];
					$sku = $row['sku'] = $items[$sku]['sku'];
					$row = Items_Service_CsvImport::placeholders($row, ['sku' => $sku]);
					if($itemId === 0) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid item parent ID', 'reference_invalid', 'sku');
					if(!isset($current[$itemId])) $current[$itemId] = $itemId > 0 ? $this->getPositions($itemId)->toArray() : [];
					foreach($current[$itemId] as $attribute) {
						if($attribute['title'] && $attribute['description']) {
							foreach($row as $key => $value) $row[$key] = str_replace('#'.$attribute['title'].'#', $attribute['description'], $value);
						}
					}
					$validation->placeholders($row + ['_line' => $line]);
				}
				$row = $this->validateImportAttribute($row, $line, $columns, $validation, $source);
				if(isset($row['currency']) && !$validation->failed($source, 'currency')) $row['currency'] = $validation->capture($source, 'currency', fn() => Items_Service_CsvImport::currency($row['currency'], $currencies, $line));
				if(!empty($row['manufacturerid']) && !in_array($row['manufacturerid'], $manufacturers)) $validation->add($source, 'manufacturerid', 'reference_missing');
				if($validation->failed($source, 'title') || $validation->failed($source, 'set') || $validation->failed($source, 'value') || $validation->failed($source, 'description')) { $validation->checked($source); continue; }
				$key = $sku === 'FORM_CALC'
					? [$sku, $row['title'], trim($row['description'])]
					: [$sku, $row['set'] ?? '', $row['title'], $row['value'] ?? '', $row['description'] ?? ''];
				$key = json_encode($key);
				if(isset($seen[$key])) {
					if(!$validation->failed($seen[$key], 'title')) $validation->add($seen[$key], 'title', 'duplicate_attribute');
					throw new Items_Service_ImportValueError('CSV row '.$line.': duplicate attribute (sku, set, title, value, description)', 'duplicate_attribute', 'title');
				}
				$seen[$key] = $source;
				$row['parentid'] = $itemId;
				$row['itemid'] = $itemId;
				$attributes[$itemId][] = $row;
			} catch(Items_Service_ImportValueError $e) {
				$validation->add($source, $e->field ?: $identityField, $e->reason, $e->context, $e->getMessage());
			}
			$validation->checked($source);
		}

		$validation->finish();

		return $attributes;
	}

	public function saveImport(array $attributes, array $identities = []): array
	{
		Items_Service_CsvImport::requireTransaction($this->getAdapter());
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$setDb = (new Items_Model_DbTable_Itematrset(['db' => $adapter]))->setClientId($clientId);
		$result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0];
		// All rows and item references have been checked before the first write.
		foreach($attributes as $itemId => $itemRows) {
			$itemId = $identities[$itemId] ?? $itemId;
			$plan = $this->importPlan($itemId, $itemRows);
			// An identical list keeps its rows, groups and IDs without any write.
			if($plan['unchanged']) { $result['unchanged'] += count($itemRows); continue; }
			if($itemId === 0) {
				$result['removed'] += $this->delete([$adapter->quoteInto('clientid = ?', $clientId), 'parentid = 0', $adapter->quoteInto('sku = ?', 'FORM_CALC')]);
				foreach($plan['rows'] as [$row]) $this->create($row);
				$result['created'] += count($plan['rows']);
				continue;
			}
			$sets = [];
			foreach($plan['sets'] as $title => [$id, $ordering, $current]) {
				if(!$id) $id = (int)$setDb->addPositionSet(['parentid' => $itemId, 'title' => (string)$title, 'ordering' => $ordering]);
				elseif($ordering !== $current) $setDb->updatePositionSet($id, ['ordering' => $ordering]);
				$sets[$title] = $id;
			}
			foreach($plan['rows'] as [$row, $id, $current, $title]) {
				$row['atrsetid'] = $title === '' ? 0 : $sets[$title];
				if(!$id) { $this->create($this->preparePositionData($row)); $result['created']++; }
				elseif($current['_fill'] || (int)$current['ordering'] !== $row['ordering'] || (int)$current['atrsetid'] !== $row['atrsetid']) { $this->updatePosition($id, $current['_fill'] + ['ordering' => $row['ordering'], 'atrsetid' => $row['atrsetid']]); $result['updated']++; }
				else $result['unchanged']++;
			}
			$result['removed'] += count($plan['removed']);
			$where = [$adapter->quoteInto('clientid = ?', $clientId), $adapter->quoteInto('parentid = ?', $itemId)];
			if($plan['removed']) $this->update(['deleted' => 1], array_merge($where, [$adapter->quoteInto('id IN (?)', $plan['removed'])]));
			if($plan['removedSets']) $setDb->update(['deleted' => 1], array_merge($where, [$adapter->quoteInto('id IN (?)', $plan['removedSets'])]));
		}
		return $result;
	}

	// Counts for the import preview: replaced lists, unchanged lists and rows that keep their ID.
	public function previewImport(array $attributes): array
	{
		$result = ['unchangedLists' => 0, 'kept' => 0, 'removed' => 0, 'removedGroups' => 0];
		foreach($attributes as $itemId => $itemRows) {
			$plan = $this->importPlan($itemId, $itemRows);
			if($plan['unchanged']) $result['unchangedLists']++;
			$result['kept'] += count(array_filter(array_column($plan['rows'], 1)));
			$result['removed'] += count($plan['removed']);
			$result['removedGroups'] += count($plan['removedSets']);
		}
		return $result;
	}

	// Incoming rows keep the ID of an active row of the same item with exactly the values the import would store;
	// groups keep their ID by title. Other rows and groups are replaced as before. Rows added outside the import lack the
	// item SKU and item ID; these two derivable fields count as the item's own and are filled in place when such a row
	// is kept. Each stored row is kept for at most one incoming row, exact matches first.
	protected function importPlan(int $itemId, array $itemRows): array
	{
		$adapter = $this->getAdapter();
		$setDb = (new Items_Model_DbTable_Itematrset(['db' => $adapter]))->setClientId($this->getClientId());
		if($itemId === 0) $current = $adapter->fetchAll('SELECT * FROM itematr WHERE clientid = ? AND parentid = 0 AND sku = ? AND deleted = 0 ORDER BY ordering, id', [$this->getClientId(), 'FORM_CALC']);
		else $current = $itemId > 0 ? $this->getPositions($itemId)->toArray() : [];
		$currentSets = $itemId > 0 ? $setDb->getPositionSets($itemId)->toArray() : [];
		$titles = array_column($currentSets, 'title', 'id');
		$itemSku = $itemId > 0 ? (string)($itemRows ? reset($itemRows)['sku'] : '') : '';
		$available = [];
		foreach($current as $row) {
			$row['_fill'] = [];
			if($itemSku !== '' && ($row['sku'] === null || $row['sku'] === '')) $row['_fill']['sku'] = $itemSku;
			if($itemId > 0 && (int)$row['itemid'] === 0) $row['_fill']['itemid'] = $itemId;
			$available[$this->importIdentity($row['_fill'] + $row, (int)$row['atrsetid'] === 0 ? '' : ($titles[$row['atrsetid']] ?? null))][] = $row;
		}
		foreach($available as &$list) usort($list, static fn($a, $b) => count($a['_fill']) <=> count($b['_fill']));
		unset($list);
		$sets = []; $byTitle = []; $orderings = []; $rows = [];
		foreach($currentSets as $set) $byTitle[(string)$set['title']] ??= $set;
		foreach($itemRows as $row) {
			$title = $itemId > 0 ? (string)($row['set'] ?? '') : '';
			if($title !== '' && !isset($sets[$title])) $sets[$title] = [isset($byTitle[$title]) ? (int)$byTitle[$title]['id'] : 0, count($sets) + 1, isset($byTitle[$title]) ? (int)$byTitle[$title]['ordering'] : null];
			unset($row['set']);
			$row['parentid'] = $row['itemid'] = $itemId;
			$row['masterid'] = null;
			$row['atrsetid'] = 0;
			$row['ordering'] = $orderings[$title] = ($orderings[$title] ?? 0) + 1;
			$key = $this->importIdentity($row, $title);
			$match = empty($available[$key]) ? null : array_shift($available[$key]);
			$rows[] = [$row, $match ? (int)$match['id'] : 0, $match, $title];
		}
		$removed = [];
		foreach($available as $list) foreach($list as $row) $removed[] = (int)$row['id'];
		$removedSets = array_values(array_diff(array_map('intval', array_column($currentSets, 'id')), array_filter(array_column($sets, 0))));
		$unchanged = !$removed && !$removedSets;
		foreach($sets as [$id, $ordering, $old]) if(!$id || $ordering !== $old) $unchanged = false;
		foreach($rows as [$row, $id, $match, $title]) if(!$id || $match['_fill'] || (int)$match['ordering'] !== $row['ordering'] || (int)$match['atrsetid'] !== ($title === '' ? 0 : $sets[$title][0])) $unchanged = false;
		return ['rows' => $rows, 'sets' => $sets, 'removed' => $removed, 'removedSets' => $removedSets, 'unchanged' => $unchanged];
	}

	// Stored values compared exactly; decimals by their stored number, absent import columns as the NULL a new row gets.
	// Empty text columns equal NULL because CSV and Excel cannot tell them apart.
	protected function importIdentity(array $row, ?string $set): string
	{
		$values = [$set];
		foreach(array_merge(self::IMPORT_FIELDS, ['itemid', 'masterid']) as $field) {
			$value = $row[$field] ?? null;
			// decimal(12,4) values have at most 12 significant digits and convert exactly; NULL stays distinct from 0.
			if($value !== null && in_array($field, ['price', 'taxrate', 'priceruleamount', 'quantity', 'total'], true)) $value = number_format((float)$value, 4, '.', '');
			elseif($value === '' && !in_array($field, ['manufacturerid', 'itemid', 'masterid'], true)) $value = null;
			$values[] = $value === null ? null : (string)$value;
		}
		return json_encode($values);
	}

	protected function validateImportAttribute(array $row, int $line, array $columns, Items_Service_ImportValidation $validation, array $source): array
	{
		foreach($row as $field => $value) {
			$column = $columns[$field] ?? [];
			if(!mb_check_encoding($value, 'UTF-8') || strpos($value, "\0") !== false
				|| mb_strlen($value, 'UTF-8') > ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 255)
				|| strlen($value) > ($column['CHARACTER_OCTET_LENGTH'] ?? 1020)
				|| (in_array($column['CHARACTER_SET_NAME'] ?? '', ['utf8', 'utf8mb3'], true) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value))) {
				$validation->add($source, $field, 'text', [], 'CSV row '.$line.': invalid or oversized '.$field);
			}
		}
		foreach(['sku', 'title'] as $field) if(trim($row[$field]) === '' && !$validation->failed($source, $field)) $validation->add($source, $field, 'required');
		if($row['sku'] === 'FORM_CALC') {
			$value = trim($row['value']);
			if(!preg_match('/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/D', $value) || !is_finite((float)str_replace(',', '.', $value))) $validation->add($source, 'value', 'formcalc', [], 'CSV row '.$line.': invalid FORM_CALC value');
			if($row['title'] === 'referenzleistung' && trim($row['description']) === '') $validation->add($source, 'description', 'required');
		}
		foreach(['price', 'taxrate', 'priceruleamount', 'quantity', 'total', 'dewawidiscount'] as $field) {
			if(!isset($row[$field])) continue;
			if($validation->failed($source, $field)) { unset($row[$field]); continue; }
			if(trim($row[$field]) === '') $row[$field] = null;
			else {
				$value = $validation->capture($source, $field, fn() => Items_Service_CsvImport::decimal($row[$field], $line, $field));
				if($value !== null) $row[$field] = $value; else unset($row[$field]);
			}
		}
		if($validation->failed($source, 'manufacturerid')) unset($row['manufacturerid']);
		if(isset($row['manufacturerid'])) {
			if($row['manufacturerid'] === '') $row['manufacturerid'] = null;
			elseif(!ctype_digit($row['manufacturerid']) || (float)$row['manufacturerid'] > 2147483647) {
				$validation->add($source, 'manufacturerid', 'integer');
				unset($row['manufacturerid']);
			}
		}
		$row = $validation->capture($source, 'dewawidiscount', fn() => Items_Service_CsvImport::discount($row, (string)($row['dewawidiscount'] ?? ''), $line, !$validation->failed($source, 'price'))) ?? $row;
		if(!$validation->failed($source, 'priceruleaction')) $validation->capture($source, 'priceruleaction', fn() => Items_Service_CsvImport::priceRule($row, $line));
		unset($row['dewawidiscount']);
		return $row;
	}

	public function getPositionsBySku(
		string $sku,
		?int $setId = null
	) {
		$select = $this->select()
			->where('sku = ?', $sku)
			->where('clientid = ?', $this->getClientId())
			->where('deleted = ?', 0)
			->order('ordering ASC');

		if($setId !== null) {
			$select->where(
				'atrsetid = ?',
				$setId
			);
		}

		return $this->fetchAll($select);
	}
}
