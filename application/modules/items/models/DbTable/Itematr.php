<?php

class Items_Model_DbTable_Itematr extends DEEC_Model_DbTable_Position
{
	protected $_name = 'itematr';

	protected string $setField = 'atrsetid';

	public function importCsv($stream, string $separator = ',', string $enclosure = '"'): array
	{
		if(!is_resource($stream) || !stream_get_meta_data($stream)['seekable'] || !in_array($separator, [',', ';'], true) || !in_array($enclosure, ['"', "'"], true)) {
			throw new InvalidArgumentException('Invalid CSV input or delimiters');
		}

		$header = $this->readImportRecord($stream, $separator, $enclosure, 1);
		if(!$header) throw new InvalidArgumentException('CSV header is missing');
		$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
		$map = [];
		foreach($header as $index => $column) {
			$column = trim($column);
			if($column === '') continue;
			if(isset($map[$column])) throw new InvalidArgumentException('Duplicate CSV column: '.$column);
			$map[$column] = $index;
		}
		foreach(['sku', 'title'] as $column) {
			if(!isset($map[$column])) throw new InvalidArgumentException('Missing CSV column: '.$column);
		}

		// IDs, tenant ownership, hierarchy and audit fields are never imported.
		$fields = ['sku', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku', 'set'];
		$rows = [];
		$line = 1;
		while(($record = $this->readImportRecord($stream, $separator, $enclosure, ++$line)) !== false) {
			if(count(array_filter($record, static fn($value) => trim((string)$value) !== '')) === 0) continue;
			if(count($record) !== count($header)) throw new InvalidArgumentException('CSV row '.$line.': incorrect column count');
			$row = [];
			foreach($fields as $field) {
				if(isset($map[$field])) $row[$field] = $record[$map[$field]];
			}
			if(($row['sku'] ?? '') === 'FORM_CALC') {
				foreach(['value', 'description'] as $column) {
					if(!isset($map[$column])) throw new InvalidArgumentException('Missing FORM_CALC column: '.$column);
				}
			}
			$row['_line'] = $line;
			if(isset($map['dewawidiscount'])) $row['dewawidiscount'] = $record[$map['dewawidiscount']];
			$rows[] = $row;
		}
		if(!$rows) throw new InvalidArgumentException('CSV contains no attributes');

		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		if($adapter->getConnection()->inTransaction()) throw new RuntimeException('Attribute import requires its own transaction');
		$engines = $adapter->fetchPairs('SELECT t.TABLE_NAME, e.TRANSACTIONS FROM information_schema.TABLES t JOIN information_schema.ENGINES e ON e.ENGINE = t.ENGINE WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME IN (?, ?)', ['itematr', 'itematrset']);
		if(count($engines) !== 2 || in_array(false, array_map(static fn($value) => $value === 'YES', $engines), true)) {
			throw new RuntimeException('Attribute import requires transactional itematr and itematrset tables');
		}

		// The lock also covers an empty first import, for which no attribute row can be locked.
		$lock = Items_Service_CsvImport::lockName($adapter, $clientId);
		if((int)$adapter->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) throw new RuntimeException('Another attribute import is running; please retry');
		try {
			$adapter->beginTransaction();
			try {
				$setDb = new Items_Model_DbTable_Itematrset(['db' => $adapter]);
				$setDb->setClientId($clientId);
				$columns = $adapter->fetchAssoc("SELECT COLUMN_NAME, CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itematr'");
				$columns['set'] = $adapter->fetchRow("SELECT CHARACTER_SET_NAME, CHARACTER_MAXIMUM_LENGTH, CHARACTER_OCTET_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'itematrset' AND COLUMN_NAME = 'title'");
				$currencies = isset($map['currency']) ? Items_Service_CsvImport::references($adapter, $clientId, 'currency') : [];
				$manufacturers = isset($map['manufacturerid']) ? array_column(Items_Service_CsvImport::references($adapter, $clientId, 'manufacturer'), 'id') : [];
				$attributes = [];
				$items = Items_Service_CsvImport::items($adapter, $clientId, array_values(array_filter(array_column($rows, 'sku'), static fn($sku) => $sku !== 'FORM_CALC')));
				$current = [];
				$seen = [];
				foreach($rows as $row) {
					$line = $row['_line'];
					unset($row['_line']);
					$sku = $row['sku'];
					$itemId = 0;
					if($sku !== 'FORM_CALC') {
						if(empty($items[$sku])) throw new InvalidArgumentException('CSV row '.$line.': unknown item SKU');
						$itemId = (int)$items[$sku]['id'];
						$sku = $row['sku'] = $items[$sku]['sku'];
						$row = Items_Service_CsvImport::placeholders($row, ['sku' => $sku]);
						if($itemId < 1) throw new InvalidArgumentException('CSV row '.$line.': invalid item parent ID');
						if(!isset($current[$itemId])) $current[$itemId] = $this->getPositions($itemId)->toArray();
						foreach($current[$itemId] as $attribute) {
							if($attribute['title'] && $attribute['description']) {
								foreach($row as $key => $value) $row[$key] = str_replace('#'.$attribute['title'].'#', $attribute['description'], $value);
							}
						}
					}
					$row = $this->validateImportAttribute($row, $line, $columns);
					if(isset($row['currency'])) $row['currency'] = Items_Service_CsvImport::currency($row['currency'], $currencies, $line);
					if(!empty($row['manufacturerid']) && !in_array($row['manufacturerid'], $manufacturers)) throw new InvalidArgumentException('CSV row '.$line.': unknown manufacturer');
					$key = $sku === 'FORM_CALC'
						? [$sku, $row['title'], trim($row['description'])]
						: [$sku, $row['set'] ?? '', $row['title'], $row['value'] ?? '', $row['description'] ?? ''];
					$key = json_encode($key);
					if(isset($seen[$key])) throw new InvalidArgumentException('CSV row '.$line.': duplicate attribute');
					$seen[$key] = true;
					$row['parentid'] = $itemId;
					$row['itemid'] = $itemId;
					$attributes[$itemId][] = $row;
				}

				// All rows and item references have been checked before the first write.
				foreach($attributes as $itemId => $itemRows) {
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
				$adapter->commit();
			} catch(Throwable $e) {
				$adapter->rollBack();
				throw $e;
			}
		} finally {
			$adapter->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
		}
		return ['created' => count($rows)];
	}

	protected function readImportRecord($stream, string $separator, string $enclosure, int $line)
	{
		return Items_Service_CsvImport::record($stream, $separator, $enclosure, $line);
	}

	protected function validateImportAttribute(array $row, int $line, array $columns): array
	{
		foreach($row as $field => $value) {
			$column = $columns[$field] ?? [];
			if(!mb_check_encoding($value, 'UTF-8') || strpos($value, "\0") !== false
				|| mb_strlen($value, 'UTF-8') > ($column['CHARACTER_MAXIMUM_LENGTH'] ?? 255)
				|| strlen($value) > ($column['CHARACTER_OCTET_LENGTH'] ?? 1020)
				|| (in_array($column['CHARACTER_SET_NAME'] ?? '', ['utf8', 'utf8mb3'], true) && preg_match('/[\x{10000}-\x{10FFFF}]/u', $value))) {
				throw new InvalidArgumentException('CSV row '.$line.': invalid or oversized '.$field);
			}
		}
		foreach(['sku', 'title'] as $field) {
			if(trim($row[$field]) === '') throw new InvalidArgumentException('CSV row '.$line.': missing '.$field);
		}
		if($row['sku'] === 'FORM_CALC') {
			$value = trim($row['value']);
			if(!preg_match('/^[+-]?(?:\d+(?:[.,]\d+)?|[.,]\d+)$/D', $value) || !is_finite((float)str_replace(',', '.', $value))) {
				throw new InvalidArgumentException('CSV row '.$line.': invalid FORM_CALC value');
			}
			if($row['title'] === 'referenzleistung' && trim($row['description']) === '') {
				throw new InvalidArgumentException('CSV row '.$line.': missing reference item description');
			}
		}
		foreach(['price', 'taxrate', 'priceruleamount', 'quantity', 'total', 'dewawidiscount'] as $field) {
			if(!isset($row[$field])) continue;
			$value = str_replace(',', '.', trim($row[$field]));
			if($value === '') {
				$row[$field] = null;
				continue;
			}
			if(!preg_match('/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/D', $value) || abs((float)$value) >= 100000000
				|| (strpos($value, '.') !== false && strlen(rtrim(substr(strrchr($value, '.'), 1), '0')) > 4)) {
				throw new InvalidArgumentException('CSV row '.$line.': invalid decimal '.$field);
			}
			$row[$field] = $value;
		}
		if(isset($row['manufacturerid'])) {
			if($row['manufacturerid'] === '') $row['manufacturerid'] = null;
			elseif(!ctype_digit($row['manufacturerid']) || (float)$row['manufacturerid'] > 2147483647) throw new InvalidArgumentException('CSV row '.$line.': invalid manufacturerid');
		}
		$row = Items_Service_CsvImport::discount($row, (string)($row['dewawidiscount'] ?? ''), $line);
		Items_Service_CsvImport::priceRule($row, $line);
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
