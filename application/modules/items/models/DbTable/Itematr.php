<?php

class Items_Model_DbTable_Itematr extends DEEC_Model_DbTable_Position
{
	protected $_name = 'itematr';

	protected string $setField = 'atrsetid';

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
				$row = array_intersect_key($row, array_flip(['sku', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku', 'set', 'dewawidiscount']));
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
		// All rows and item references have been checked before the first write.
		foreach($attributes as $itemId => $itemRows) {
			$itemId = $identities[$itemId] ?? $itemId;
			$where = [$adapter->quoteInto('clientid = ?', $clientId), $adapter->quoteInto('parentid = ?', $itemId)];
			if($itemId === 0) {
				$where[] = $adapter->quoteInto('sku = ?', 'FORM_CALC');
				$this->delete($where);
			} else {
				$this->update(['deleted' => 1], $where);
				$setDb->update(['deleted' => 1], $where);
			}
			$sets = [];
			$orderings = [];
			foreach($itemRows as $row) {
				$row['parentid'] = $row['itemid'] = $itemId;
				$setId = 0;
				if($itemId > 0 && isset($row['set']) && $row['set'] !== '') {
					$title = $row['set'];
					if(!isset($sets[$title])) $sets[$title] = $setDb->addPositionSet(['parentid' => $itemId, 'title' => $title, 'ordering' => count($sets) + 1]);
					$setId = (int)$sets[$title];
				}
				unset($row['set']);
				$row['atrsetid'] = $setId;
				$row['masterid'] = null;
				$row['ordering'] = $orderings[$setId] = ($orderings[$setId] ?? 0) + 1;
				// Only this validated import path creates historical parentless FORM_CALC rows.
				if($itemId > 0) $row = $this->preparePositionData($row);
				$this->create($row);
			}
		}
		return ['created' => array_sum(array_map('count', $attributes))];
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
