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

	// A value takes the form of its stored data type in every write, as on the item page and in the import (PD-02 P1): a
	// number with a point, a boolean 1 or 0. Anything else is refused with the reason and never stored. The caller holds
	// the row lock.
	public function updatePosition(int $id, array $data): void
	{
		if(array_key_exists('value', $data) && $data['value'] !== null && trim((string)$data['value']) !== '') {
			$datatype = $this->getAdapter()->fetchOne('SELECT datatype FROM itematr WHERE id = ? AND clientid = ?', [$id, $this->getClientId()]);
			if(is_string($datatype) && $datatype !== '') {
				try {
					$data['value'] = Items_Service_AttributeIdentity::value($datatype, (string)$data['value']);
				} catch(Items_Service_ImportValueError $error) {
					$key = 'ITEMS_ATTRIBUTE_INVALID_' . strtoupper(substr($error->reason, strlen('attribute_')));
					throw new DEEC_Position_ConflictException(Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate')->t($key) : $key);
				}
			}
		}
		parent::updatePosition($id, $data);
	}

	// A copy is a new value: never its generated identity, and for a keyed attribute the next free instance of the same key
	// on the item, so the active identity stays unique (PD-02 P1). The caller holds the item lock.
	protected function preparePositionCopyData(array $data): array
	{
		$data = parent::preparePositionCopyData($data);
		unset($data['activekey']);
		if(($data['attrkey'] ?? null) !== null) {
			$data['instancekey'] = Items_Service_AttributeIdentity::nextInstance($this->getAdapter(), $this->getClientId(), (int)$data['parentid'], $data['attrkey']);
		}
		return $data;
	}

	// Without $resolvePlaceholders (a DEWAWI export file) #placeholders# are text and stay as they are.
	public function prepareImport(array $rows, ?array $items = null, ?Items_Service_ImportValidation $validation = null, bool $resolvePlaceholders = true): array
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
		$current = null;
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
					if($itemId === 0) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid item parent ID', 'reference_invalid', 'sku');
					if($resolvePlaceholders) {
						$row = Items_Service_CsvImport::placeholders($row, ['sku' => $sku]);
						$current ??= Items_Service_CsvImport::positions($adapter, $clientId, 'itematr', array_column($items, 'id'));
						foreach($current[$itemId] ?? [] as $attribute) {
							if($attribute['title'] && $attribute['description']) {
								foreach($row as $key => $value) $row[$key] = str_replace('#'.$attribute['title'].'#', $attribute['description'], $value);
							}
						}
						$validation->placeholders($row + ['_line' => $line]);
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

	// 'replace' from a product data file ($keepInternal) keeps the stored internal selection markers when the file lists
	// none of them, so a file without them (a partial export) never ends a participation; the CSV import replaces exactly.
	public function saveImport(array $attributes, array $identities = [], string $mode = 'replace', bool $keepInternal = false): array
	{
		Items_Service_CsvImport::requireTransaction($this->getAdapter());
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$setDb = (new Items_Model_DbTable_Itematrset(['db' => $adapter]))->setClientId($clientId);
		$result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0];
		$keepInternal = $keepInternal && !self::listsInternal($attributes);
		// All rows and item references have been checked before the first write; each item's plan only uses its own stored
		// rows, read before the item's first write.
		foreach(Items_Service_CsvImport::stored($attributes, fn(array $ids): array => $this->importStored($ids), $identities) as $itemId => [$itemRows, $lists]) {
			$itemId = $identities[$itemId] ?? $itemId;
			$plan = $this->importPlan($itemId, $itemRows, $mode, $keepInternal, $lists);
			// An identical list keeps its rows, groups and IDs without any write.
			if($plan['unchanged']) { $result['unchanged'] += count($itemRows); continue; }
			if($itemId === 0) {
				// Shared formulas are written anew; 'add' only rewrites the formulas the file lists.
				$where = [$adapter->quoteInto('clientid = ?', $clientId), 'parentid = 0', $adapter->quoteInto('sku = ?', 'FORM_CALC')];
				if($mode === 'add') $where[] = $adapter->quoteInto('title IN (?)', array_values(array_unique(array_map('strval', array_column(array_column($plan['rows'], 0), 'title')))));
				$result['removed'] += $this->delete($where);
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

	// Counts for the import preview: unchanged lists, rows that keep their ID, removed rows and groups, stored rows the
	// file does not list and that stay ('add'), the names of the shared formulas that stay or are removed, and the IDs of
	// the items given an empty list whose stored attributes are removed ('emptied').
	public function previewImport(array $attributes, string $mode = 'replace', bool $keepInternal = false): array
	{
		$result = ['unchangedLists' => 0, 'kept' => 0, 'removed' => 0, 'removedGroups' => 0, 'removedLists' => 0, 'changed' => 0, 'retained' => 0, 'retainedLists' => 0, 'details' => [], 'spelling' => [], 'formulas' => ['retained' => [], 'removed' => []], 'emptied' => []];
		$keepInternal = $keepInternal && !self::listsInternal($attributes);
		foreach(Items_Service_CsvImport::stored($attributes, fn(array $ids): array => $this->importStored($ids)) as $itemId => [$itemRows, $lists]) {
			$plan = $this->importPlan($itemId, $itemRows, $mode, $keepInternal, $lists);
			if($plan['unchanged']) $result['unchangedLists']++;
			$result['kept'] += count(array_filter(array_column($plan['rows'], 1)));
			// Changed values of listed attributes replace their stored rows, which stay as history; the rest is removed.
			$result['changed'] += $plan['changed'];
			$result['removed'] += count($plan['removed']) - $plan['changed'];
			if(count($plan['removed']) > $plan['changed']) $result['removedLists']++;
			if(!$itemRows && $itemId > 0 && $plan['removed']) $result['emptied'][] = $itemId;
			$result['removedGroups'] += count($plan['removedSets']);
			$result['retained'] += count($plan['retained']);
			if($plan['retained']) $result['retainedLists']++;
			if($plan['retained'] && $itemId) $result['details'][$itemId] = array_column($plan['retained'], 'title');
			// A new title that differs from a stored one of its group only in case or spacing is another attribute.
			if($itemId) foreach($plan['rows'] as [$row, $id, $match, $title]) {
				if($id) continue;
				$similar = array_filter($plan['stored'], fn(array $stored): bool => $stored['title'] !== $row['title'] && $stored['group'] === $title && self::spelling($stored['title']) === self::spelling($row['title']));
				if($similar) $result['spelling'][] = [$itemId, $title, $row['title'], reset($similar)['title']];
			}
			if($itemId === 0) {
				$listed = array_column(array_column($plan['rows'], 0), 'title');
				$stored = $this->getAdapter()->fetchCol('SELECT DISTINCT title FROM itematr WHERE clientid = ? AND parentid = 0 AND sku = ? AND deleted = 0 ORDER BY title', [$this->getClientId(), 'FORM_CALC']);
				$result['formulas']['retained'] = array_values(array_diff($stored, $listed));
				$result['formulas']['removed'] = $mode === 'add' ? [] : $result['formulas']['retained'];
				if($mode !== 'add') $result['formulas']['retained'] = [];
			}
		}
		return $result;
	}

	// Stored rows and groups of the items of one import step in one read (see Items_Service_CsvImport::positions()).
	protected function importStored(array $itemIds): array
	{
		return [Items_Service_CsvImport::positions($this->getAdapter(), $this->getClientId(), 'itematr', $itemIds), Items_Service_CsvImport::positions($this->getAdapter(), $this->getClientId(), 'itematrset', $itemIds)];
	}

	private static function spelling(string $title): string { return mb_strtolower(preg_replace('/\s+/u', ' ', trim($title)), 'UTF-8'); }

	// Internal selection markers by title, trimmed and case-insensitive like the public filters.
	private static function internal(string $title): bool { return Items_Service_AttributeVisibility::internalTitle($title); }

	public static function listsInternal(array $attributes): bool
	{
		foreach($attributes as $itemRows) foreach($itemRows as $row) if(self::internal((string)$row['title'])) return true;
		return false;
	}

	// Incoming rows keep the ID of an active row of the same item with exactly the values the import would store;
	// groups keep their ID by title. Rows added outside the import lack the item SKU and item ID; these two derivable
	// fields count as the item's own and are filled in place when such a row is kept. Each stored row is kept for at most
	// one incoming row, exact matches first. 'replace' replaces the item's list. 'add' only replaces the attributes the
	// file lists (group and title; FORM_CALC by title): rows with exactly the listed values stay, changed values are new
	// rows in the position of the stored ones, which stay as history, further rows are appended, and stored attributes
	// the file does not list stay; columns the file does not contain keep the stored values of the listed attributes.
	// $keepInternal keeps the internal markers of an item with their ID, ordering and group, and that group.
	// $lists holds the stored rows and groups of the items, as importStored() reads them.
	protected function importPlan(int $itemId, array $itemRows, string $mode = 'replace', bool $keepInternal = false, array $lists = []): array
	{
		$adapter = $this->getAdapter();
		$setDb = (new Items_Model_DbTable_Itematrset(['db' => $adapter]))->setClientId($this->getClientId());
		if($itemId === 0) $current = $adapter->fetchAll('SELECT * FROM itematr WHERE clientid = ? AND parentid = 0 AND sku = ? AND deleted = 0 ORDER BY ordering, id', [$this->getClientId(), 'FORM_CALC']);
		else $current = $itemId > 0 ? $lists[0][$itemId] ?? $this->getPositions($itemId)->toArray() : [];
		$currentSets = $itemId > 0 ? $lists[1][$itemId] ?? $setDb->getPositionSets($itemId)->toArray() : [];
		$titles = array_column($currentSets, 'title', 'id');
		$itemSku = $itemId > 0 ? (string)($itemRows ? reset($itemRows)['sku'] : '') : '';
		$setOf = static fn(array $row): ?string => (int)$row['atrsetid'] === 0 ? '' : ($titles[$row['atrsetid']] ?? null);
		$listed = [];
		foreach($itemRows as $row) $listed[json_encode([$itemId > 0 ? (string)($row['set'] ?? '') : '', (string)$row['title']])] = true;
		$available = $retained = $previous = [];
		foreach($current as $row) {
			$group = json_encode([$setOf($row) ?? '', (string)$row['title']]);
			if(($mode === 'add' && !isset($listed[$group])) || ($keepInternal && $itemId > 0 && self::internal((string)$row['title']))) { $retained[] = $row; continue; }
			$previous[$group][] = $row;
			$row['_fill'] = [];
			if($itemSku !== '' && ($row['sku'] === null || $row['sku'] === '')) $row['_fill']['sku'] = $itemSku;
			if($itemId > 0 && (int)$row['itemid'] === 0) $row['_fill']['itemid'] = $itemId;
			$available[$this->importIdentity($row['_fill'] + $row, $setOf($row))][] = $row;
		}
		foreach($available as &$list) usort($list, static fn($a, $b) => count($a['_fill']) <=> count($b['_fill']));
		unset($list);
		$sets = []; $byTitle = []; $orderings = []; $rows = [];
		foreach($currentSets as $set) $byTitle[(string)$set['title']] ??= $set;
		// 'replace' numbers around the kept markers, so their rows and groups need no write.
		$taken = ['sets' => [], 'rows' => []]; $setOrdering = 0;
		$fileSets = array_map(static fn(array $row): string => (string)($row['set'] ?? ''), $itemRows);
		$setRows = array_column($currentSets, null, 'id');
		if($mode !== 'add') foreach($retained as $row) {
			$taken['rows'][$setOf($row) ?? ''][] = (int)$row['ordering'];
			if(isset($setRows[$row['atrsetid']]) && !in_array($setOf($row), $fileSets, true)) $taken['sets'][] = (int)$setRows[$row['atrsetid']]['ordering'];
		}
		$next = static function(int $ordering, array $taken): int { while(in_array(++$ordering, $taken, true)); return $ordering; };
		$lastSet = $currentSets ? max(array_map('intval', array_column($currentSets, 'ordering'))) : 0;
		foreach($itemRows as $row) {
			$title = $itemId > 0 ? (string)($row['set'] ?? '') : '';
			// In mode add columns the file does not contain keep the stored values; the n-th listed row of a group and
			// title takes them from the n-th stored one.
			$group = json_encode([$title, (string)$row['title']]);
			$previousRow = $mode === 'add' && !empty($previous[$group]) ? array_shift($previous[$group]) : null;
			if($previousRow) foreach(self::IMPORT_FIELDS as $field) if(!array_key_exists($field, $row)) $row[$field] = $previousRow[$field];
			if($title !== '' && !isset($sets[$title])) {
				$stored = $byTitle[$title] ?? null;
				// Added groups follow the stored ones; 'replace' numbers the groups in file order.
				$ordering = $mode === 'add' ? ($stored ? (int)$stored['ordering'] : ++$lastSet) : $setOrdering = $next($setOrdering, $taken['sets']);
				$sets[$title] = [$stored ? (int)$stored['id'] : 0, $ordering, $stored ? (int)$stored['ordering'] : null];
			}
			unset($row['set']);
			$row['parentid'] = $row['itemid'] = $itemId;
			$row['masterid'] = null;
			$row['atrsetid'] = 0;
			$row['ordering'] = $orderings[$title] = $next($orderings[$title] ?? 0, $taken['rows'][$title] ?? []);
			$key = $this->importIdentity($row, $title);
			$match = empty($available[$key]) ? null : array_shift($available[$key]);
			$rows[] = [$row, $match ? (int)$match['id'] : 0, $match, $title];
		}
		$changed = 0;
		if($mode === 'add') {
			// Remaining stored rows of a listed attribute stay as history; its changed values are new rows in their place.
			$spare = $positions = [];
			foreach($available as $list) foreach($list as $row) $spare[json_encode([$setOf($row) ?? '', (string)$row['title']])][] = $row;
			foreach($spare as $group => $list) {
				usort($list, static fn($a, $b) => [(int)$a['ordering'], (int)$a['id']] <=> [(int)$b['ordering'], (int)$b['id']]);
				$positions[$group] = array_map('intval', array_column($list, 'ordering'));
			}
			$last = [];
			foreach($current as $row) $last[$setOf($row) ?? ''] = max($last[$setOf($row) ?? ''] ?? 0, (int)$row['ordering']);
			foreach($rows as $index => [$row, $id, $match, $title]) {
				$group = json_encode([$title, (string)$row['title']]);
				if($id) $row['ordering'] = (int)$match['ordering'];
				elseif(!empty($positions[$group])) { $row['ordering'] = array_shift($positions[$group]); $changed++; }
				else $row['ordering'] = $last[$title] = ($last[$title] ?? 0) + 1;
				$rows[$index] = [$row, $id, $match, $title];
			}
			$available = $spare;
		}
		$removed = [];
		foreach($available as $list) foreach($list as $row) $removed[] = (int)$row['id'];
		$removedSets = $mode === 'add' ? [] : array_values(array_diff(array_map('intval', array_column($currentSets, 'id')), array_filter(array_column($sets, 0)), array_map('intval', array_column($retained, 'atrsetid'))));
		$unchanged = !$removed && !$removedSets;
		foreach($sets as [$id, $ordering, $old]) if(!$id || $ordering !== $old) $unchanged = false;
		foreach($rows as [$row, $id, $match, $title]) if(!$id || $match['_fill'] || (int)$match['ordering'] !== $row['ordering'] || (int)$match['atrsetid'] !== ($title === '' ? 0 : $sets[$title][0])) $unchanged = false;
		$stored = array_map(static fn(array $row): array => ['title' => (string)$row['title'], 'group' => $setOf($row) ?? ''], $current);
		return ['rows' => $rows, 'sets' => $sets, 'removed' => $removed, 'removedSets' => $removedSets, 'retained' => $retained, 'stored' => $stored, 'changed' => $changed, 'unchanged' => $unchanged];
	}

	// Stored values compared exactly; decimals by their stored number, absent import columns as the NULL a new row gets.
	// Empty text columns equal NULL because CSV and Excel cannot tell them apart.
	protected function importIdentity(array $row, ?string $set): string
	{
		$values = [$set];
		foreach(array_merge(self::IMPORT_FIELDS, ['itemid', 'masterid']) as $field) $values[] = $this->importValue($field, $row[$field] ?? null);
		return json_encode($values);
	}

	protected function importValue(string $field, $value): ?string
	{
		// decimal(12,4) values have at most 12 significant digits and convert exactly; NULL stays distinct from 0.
		if($value !== null && in_array($field, ['price', 'taxrate', 'priceruleamount', 'quantity', 'total'], true)) $value = number_format((float)$value, 4, '.', '');
		elseif($value === '' && !in_array($field, ['manufacturerid', 'itemid', 'masterid'], true)) $value = null;
		return $value === null ? null : (string)$value;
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
