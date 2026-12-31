<?php

class Items_Model_DbTable_Itemopt extends DEEC_Model_DbTable_Position
{
	protected $_name = 'itemopt';

	protected string $setField = 'optsetid';

	// Stored option values an import writes besides the option data fields of Items_Service_OptionRules.
	const IMPORT_FIELDS = ['sku', 'title', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku'];

	// Option prices encode the offer state: empty or 0 is included, -1 on request, -2 unavailable.
	public static function priceState($price): string
	{
		if ($price === null || $price === '' || (float)$price == 0.0) return 'included';
		if ((float)$price == -1.0) return 'on_request';
		if ((float)$price == -2.0) return 'unavailable';
		return 'priced';
	}

	public function importCsv($stream, string $separator = ',', string $enclosure = '"', ?Items_Service_ImportValidation $validation = null): array
	{
		$validation = $validation ?? new Items_Service_ImportValidation();
		$rows = Items_Service_CsvImport::read($stream, $separator, $enclosure, ['parentsku', 'title'], $validation);
		return Items_Service_CsvImport::transaction($this->getAdapter(), $this->getClientId(), ['itemopt', 'itemoptset'], function() use ($rows, $validation) {
			return $this->saveImport($this->prepareImport($rows, null, [], $validation));
		});
	}

	public function prepareImport(array $rows, ?array $items = null, array $attributeValues = [], ?Items_Service_ImportValidation $validation = null, string $mode = 'replace', bool $resolvePlaceholders = true): array
	{
		$validation = $validation ?? new Items_Service_ImportValidation();
		$validation->setRows($rows, 'parentsku');
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$items = $items ?? Items_Service_CsvImport::items($adapter, $clientId, array_column($rows, 'parentsku'), $validation, 'parentsku');
		$columns = Items_Service_CsvImport::columns($adapter, 'itemopt');
		$setColumns = Items_Service_CsvImport::columns($adapter, 'itemoptset');
		$allowed = array_flip(array_merge(self::IMPORT_FIELDS, Items_Service_OptionRules::FIELDS));
		$map = [];
		foreach($rows as $row) if(empty($row['_invalid'])) { $map = $row; break; }
		$currencies = array_key_exists('currency', $map) ? Items_Service_CsvImport::references($adapter, $clientId, 'currency') : [];
		$makers = array_key_exists('manufacturerid', $map) || array_key_exists('manufacturer', $map) ? Items_Service_CsvImport::references($adapter, $clientId, 'manufacturer') : [];
		$manufacturers = array_column($makers, 'id');
		$attributeRows = null;
		$placeholders = [];
		$options = [];
		$seen = [];
		$sources = [];
		foreach($rows as $row) {
			$validation->resources();
			if(!empty($row['_invalid'])) { $validation->checked($row); continue; }
			$source = $row;
			$identityField = 'parentsku';
			if(!$validation->required($row, $identityField) || $validation->failed($row, $identityField)) { $validation->checked($row); continue; }
			$line = $row['_line'];
			try {
				$item = $items[$row['parentsku']] ?? null;
				if(!$item) throw new Items_Service_ImportValueError('CSV row '.$line.': unknown parent SKU', 'reference_missing', 'parentsku');
				$itemId = (int)$item['id'];
				// Without $resolvePlaceholders (a DEWAWI export file) #placeholders# are text and stay as they are.
				if(!$resolvePlaceholders) $placeholders[$itemId] = [];
				elseif(!isset($placeholders[$itemId])) {
					$attributeRows ??= Items_Service_CsvImport::positions($adapter, $clientId, 'itematr', array_column($items, 'id'));
					$placeholders[$itemId] = $attributeValues[$itemId] ?? array_column($attributeRows[$itemId] ?? [], 'description', 'title');
					$placeholders[$itemId]['sku'] = $item['sku'];
				}
				// The manufacturer may be named (VM-55), as for attributes.
				$data = Items_Service_CsvImport::placeholders(array_intersect_key(Items_Model_DbTable_Itematr::importNames($row, $makers, $line, $source, $validation), $allowed), $placeholders[$itemId]);
				if($resolvePlaceholders) $validation->placeholders($data + ['_line' => $line, 'sku' => $row['parentsku']]);
				// An empty price means "included in the price"; the workbook preview names these options.
				if(array_key_exists('price', $row) && trim((string)$row['price']) === '') $validation->notice(['_line' => $line, 'sku' => $row['parentsku']], 'price', 'option_included', ['option' => $data['sku'] ?? '' ?: ($data['title'] ?? '')]);
				$data = $validation->fields($data, $columns, $source);
				if(!$validation->failed($source, 'title') && trim($data['title'] ?? '') === '') $validation->add($source, 'title', 'required');
				$data = $validation->capture($source, 'dewawidiscount', fn() => Items_Service_CsvImport::discount($data, $row['dewawidiscount'] ?? '', $line, !$validation->failed($source, 'price'))) ?? $data;
				$validation->capture($source, 'priceruleaction', fn() => Items_Service_CsvImport::priceRule($data, $line));
				$data = $validation->capture($source, 'deliverymode', fn() => Items_Service_OptionRules::normalize($data, $line)) ?? $data;
				if(isset($data['currency'])) $data['currency'] = $validation->capture($source, 'currency', fn() => Items_Service_CsvImport::currency($data['currency'], $currencies, $line));
				if(!empty($data['manufacturerid']) && !in_array($data['manufacturerid'], $manufacturers)) $validation->add($source, 'manufacturerid', 'reference_missing');
				$set = Items_Service_CsvImport::placeholders(['title' => $row['set'] ?? ''], $placeholders[$itemId]);
				$validation->fields(['set' => $set['title']], ['set' => $setColumns['title']], $source);
				$data['set'] = $set['title'];
				if($validation->failed($source, 'title') || $validation->failed($source, 'sku')) { $validation->checked($source); continue; }
				$key = $this->importKey($data);
				if(isset($seen[$itemId][$key])) {
					$optionIdentityField = ($data['sku'] ?? '') !== '' ? 'sku' : 'title';
					$context = ['identity' => 'set, '.$optionIdentityField];
					if(!$validation->failed($seen[$itemId][$key], $optionIdentityField)) $validation->add($seen[$itemId][$key], $optionIdentityField, 'duplicate_option', $context);
					throw new Items_Service_ImportValueError('CSV row '.$line.': duplicate option identity (set, '.$optionIdentityField.')', 'duplicate_option', $optionIdentityField, $context);
				}
				$seen[$itemId][$key] = $source;
				$sources[$itemId][] = $source;
				// Option data columns missing in the import keep the stored values (new options get none); an empty cell clears.
				$options[$itemId][] = array_replace(array_fill_keys(array_diff(array_keys($allowed), Items_Service_OptionRules::FIELDS), null), ['value' => null], $data);
			} catch(Items_Service_ImportValueError $e) {
				$validation->add($source, $e->field ?: $identityField, $e->reason, $e->context, $e->getMessage());
			}
			$validation->checked($source);
		}
		// Rules name option codes of the same item and are checked on the resulting option list, with stored option data
		// for columns the import does not contain.
		// With 'add' the stored options the file does not list stay part of the list; their broken rules are reported on the
		// item's first imported row.
		foreach(Items_Service_CsvImport::stored($options, fn(array $ids): array => $this->importStored($ids)) as $itemId => [$itemOptions, $lists]) foreach(Items_Service_OptionRules::check($this->effectiveOptions($itemId, $itemOptions, $mode, $lists)) as $index => [$field, $reason, $code]) {
			$source = $sources[$itemId][$index] ?? reset($sources[$itemId]);
			if(!isset($sources[$itemId][$index])) $field = 'sku';
			if(!$validation->failed($source, $field)) $validation->add($source, $field, $reason, ['code' => $code]);
		}

		$validation->finish();

		return $options;
	}

	public function previewImport(array $options, string $mode = 'replace'): array
	{
		// 'emptied' lists the items given an empty list whose stored options are removed.
		$result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'replaced' => count($options), 'removed' => 0, 'removedGroups' => 0, 'removedLists' => 0, 'retained' => 0, 'retainedLists' => 0, 'details' => [], 'emptied' => []];
		$columns = Items_Service_CsvImport::columns($this->getAdapter(), 'itemopt');
		foreach(Items_Service_CsvImport::stored($options, fn(array $ids): array => $this->importStored($ids)) as $itemId => [$rows, $lists]) {
			$plan = $this->importPlan($itemId, $rows, $mode, $lists);
			$sets = array_column($plan['storedSets'], 'title', 'id');
			foreach($plan['options'] as [$data, $id, $ordering]) {
				$result[$id ? 'updated' : 'created']++;
				$stored = $id ? $plan['stored'][$id] : null;
				if($stored && (int)$stored['ordering'] === $ordering && (string)($sets[$stored['optsetid']] ?? '') === (string)$data['set'] && self::importSame($stored, $data, $columns)) $result['unchanged']++;
			}
			$result['removed'] += count($plan['removed']);
			if($plan['removed']) $result['removedLists']++;
			if(!$rows && $itemId > 0 && $plan['removed']) $result['emptied'][] = $itemId;
			$result['removedGroups'] += count($plan['removedSets']);
			$result['retained'] += count($plan['retained']);
			if($plan['retained']) {
				$result['retainedLists']++;
				$result['details'][$itemId] = array_column($plan['retained'], 'title');
			}
		}
		return $result;
	}

	public function saveImport(array $options, array $identities = [], string $mode = 'replace'): array
	{
		Items_Service_CsvImport::requireTransaction($this->getAdapter());
		$setDb = (new Items_Model_DbTable_Itemoptset(['db' => $this->getAdapter()]))->setClientId($this->getClientId());
		$columns = Items_Service_CsvImport::columns($this->getAdapter(), 'itemopt');
		$result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'replaced' => count($options), 'removed' => 0];
		// Each item's plan only uses its own stored rows, read before the item's first write.
		foreach(Items_Service_CsvImport::stored($options, fn(array $ids): array => $this->importStored($ids), $identities) as $itemId => [$itemRows, $lists]) {
			$itemId = $identities[$itemId] ?? $itemId;
			$plan = $this->importPlan($itemId, $itemRows, $mode, $lists);
			$sets = [];
			// Options and groups that already have exactly the imported values are not written again.
			foreach($plan['sets'] as $title => [$id, $ordering]) {
				$data = ['title' => (string)$title, 'parentid' => $itemId, 'ordering' => $ordering];
				if($id && (int)$plan['storedSets'][$id]['ordering'] !== $data['ordering']) $setDb->updatePositionSet($id, $data);
				$sets[$title] = $id ?: (int)$setDb->addPositionSet($data);
			}
			foreach($plan['options'] as [$data, $id, $ordering]) {
				$setId = $sets[$data['set']] ?? 0;
				unset($data['set']);
				$data += ['parentid' => $itemId, 'itemid' => $itemId, 'optsetid' => $setId, 'masterid' => null, 'ordering' => $ordering];
				if($id && self::importSame($plan['stored'][$id], $data, $columns)) {
					$result['unchanged']++;
				} elseif($id) {
					$this->updatePosition($id, $data);
					$result['updated']++;
				} else {
					// Ordering is already known; addPosition would normalize all siblings per row.
					$this->create($this->preparePositionData($data));
					$result['created']++;
				}
			}
			foreach(array_chunk($plan['removed'], 500) as $ids) $this->deleteByIds($ids);
			foreach(array_chunk($plan['removedSets'], 500) as $ids) $setDb->deletePositionSets($ids);
			$result['removed'] += count($plan['removed']);
		}
		return $result;
	}

	// Imported options keep the ID of the stored option with the same group and code (or title). 'replace' replaces the
	// item's list in file order. 'add' keeps the stored options and groups the file does not list: listed options keep their
	// position, new options and groups are appended.
	// $lists holds the stored options and groups of the items, as importStored() reads them.
	protected function importPlan(int $itemId, array $itemRows, string $mode = 'replace', array $lists = []): array
	{
		$setDb = (new Items_Model_DbTable_Itemoptset(['db' => $this->getAdapter()]))->setClientId($this->getClientId());
		$currentSets = $itemId > 0 ? $lists[1][$itemId] ?? $setDb->getPositionSets($itemId)->toArray() : [];
		$current = $itemId > 0 ? $lists[0][$itemId] ?? $this->getPositions($itemId)->toArray() : [];
		$setsByTitle = [];
		foreach($currentSets as $set) $setsByTitle[$set['title']][] = $set;
		$setTitles = array_column($currentSets, 'title', 'id');
		$existing = []; $byIdentity = []; $incomingCounts = [];
		foreach($itemRows as $option) {
			$key = $this->importKey(array_replace($option, ['set' => '']));
			$incomingCounts[$key] = ($incomingCounts[$key] ?? 0) + 1;
		}
		foreach($current as $option) {
			$option['set'] = $setTitles[$option['optsetid']] ?? '';
			$existing[$this->importKey($option)][] = $option;
			$byIdentity[$this->importKey(array_replace($option, ['set' => '']))][] = $option;
		}
		$add = $mode === 'add';
		$lastSet = $currentSets ? max(array_map('intval', array_column($currentSets, 'ordering'))) : 0;
		$last = $current ? max(array_map('intval', array_column($current, 'ordering'))) : 0;
		$sets = []; $used = []; $options = []; $ordering = 0;
		foreach($itemRows as $data) {
			$title = $data['set'];
			if($title !== '' && !array_key_exists($title, $sets)) {
				$matches = $setsByTitle[$title] ?? [];
				$id = count($matches) === 1 ? (int)$matches[0]['id'] : null;
				$sets[$title] = [$id, $add ? ($id ? (int)$matches[0]['ordering'] : ++$lastSet) : count($sets) + 1];
			}
			$matches = $existing[$this->importKey($data)] ?? [];
			$key = $this->importKey(array_replace($data, ['set' => '']));
			if(!$matches && $incomingCounts[$key] === 1 && count($byIdentity[$key] ?? []) === 1) $matches = $byIdentity[$key];
			$id = count($matches) === 1 && !isset($used[(int)$matches[0]['id']]) ? (int)$matches[0]['id'] : null;
			if($id) $used[$id] = $id;
			$options[] = [$data, $id, $add ? ($id ? (int)$matches[0]['ordering'] : ++$last) : ++$ordering];
		}
		$unused = array_values(array_diff(array_column($current, 'id'), $used));
		$unusedSets = array_values(array_diff(array_column($currentSets, 'id'), array_column($sets, 0)));
		$stored = array_column($current, null, 'id');
		return ['sets' => $sets, 'options' => $options, 'removed' => $add ? [] : $unused, 'removedSets' => $add ? [] : $unusedSets, 'retained' => $add ? array_map(static fn($id) => $stored[$id], $unused) : [], 'stored' => $stored, 'storedSets' => array_column($currentSets, null, 'id')];
	}

	// Stored options and groups of the items of one import step in one read (see Items_Service_CsvImport::positions()).
	protected function importStored(array $itemIds): array
	{
		return [Items_Service_CsvImport::positions($this->getAdapter(), $this->getClientId(), 'itemopt', $itemIds), Items_Service_CsvImport::positions($this->getAdapter(), $this->getClientId(), 'itemoptset', $itemIds)];
	}

	// Stored values compared as the import writes them: decimals as numbers, other values as text (NULL equals empty text).
	protected static function importSame(array $stored, array $data, array $columns): bool
	{
		foreach(array_intersect_key($data, $columns) as $field => $value) {
			$old = $stored[$field];
			if(str_starts_with($columns[$field]['COLUMN_TYPE'], 'decimal') && $old !== null && $value !== null ? number_format((float)$old, 4, '.', '') !== number_format((float)$value, 4, '.', '') : (string)$old !== (string)$value) return false;
		}
		return true;
	}

	// Imported options with the stored option data of the matched existing options for fields the import does not contain,
	// followed by the stored options that stay ('add').
	protected function effectiveOptions(int $itemId, array $itemRows, string $mode = 'replace', array $lists = []): array
	{
		$fields = array_flip(Items_Service_OptionRules::FIELDS);
		if($itemId < 1) return $itemRows;
		$plan = $this->importPlan($itemId, $itemRows, $mode, $lists);
		if(!$plan['retained'] && !array_filter($itemRows, static fn(array $row): bool => (bool)array_diff_key($fields, $row))) return $itemRows;
		foreach($plan['options'] as $index => [$data, $id]) if($id) $itemRows[$index] += array_intersect_key($plan['stored'][$id], $fields);
		return array_merge(array_values($itemRows), $plan['retained']);
	}

	// Saves option data (see Items_Service_OptionRules) of one option; a change that makes a rule of the item invalid is
	// rejected with Items_Service_ImportValueError naming the changed field. Returns the stored values.
	public function updateOptionData(int $id, array $data): array
	{
		$data = array_intersect_key($data, array_flip(Items_Service_OptionRules::FIELDS));
		$option = $this->getPosition($id);
		$data = Items_Service_OptionRules::normalize($data + ['sku' => $option['sku']], 0);
		unset($data['sku']);
		if(array_key_exists('recommended', $data)) $data['recommended'] = !empty($data['recommended']) ? 1 : null;
		$options = $this->getPositions((int)$option['parentid'])->toArray();
		$before = Items_Service_OptionRules::check($options);
		foreach($options as $index => $row) if((int)$row['id'] === $id) $options[$index] = array_replace($row, $data);
		foreach(Items_Service_OptionRules::check($options) as $index => $error) if(($before[$index] ?? null) !== $error) {
			throw new Items_Service_ImportValueError('Invalid option data', $error[1], (string)key($data), ['code' => $error[2]]);
		}
		$this->updatePosition($id, $data);
		return array_intersect_key($this->getPosition($id), $data);
	}

	protected function importKey(array $row): string
	{
		return json_encode([$row['set'] ?? '', ($row['sku'] ?? '') !== '' ? ['sku', $row['sku']] : ['title', $row['title']]]);
	}
}
