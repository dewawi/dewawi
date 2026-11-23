<?php

class Items_Model_DbTable_Itemopt extends DEEC_Model_DbTable_Position
{
	protected $_name = 'itemopt';

	protected string $setField = 'optsetid';

	public function importCsv($stream, string $separator = ',', string $enclosure = '"'): array
	{
		$rows = Items_Service_CsvImport::read($stream, $separator, $enclosure, ['parentsku', 'title']);
		return Items_Service_CsvImport::transaction($this->getAdapter(), $this->getClientId(), ['itemopt', 'itemoptset'], function() use ($rows) {
			return $this->saveImport($this->prepareImport($rows));
		});
	}

	public function prepareImport(array $rows, ?array $items = null, array $attributeValues = []): array
	{
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$items = $items ?? Items_Service_CsvImport::items($adapter, $clientId, array_column($rows, 'parentsku'));
		$columns = Items_Service_CsvImport::columns($adapter, 'itemopt');
		$setColumns = Items_Service_CsvImport::columns($adapter, 'itemoptset');
		$allowed = array_flip(['sku', 'title', 'image', 'description', 'price', 'taxrate', 'priceruleamount', 'priceruleaction', 'quantity', 'total', 'currency', 'uom', 'manufacturerid', 'manufacturersku']);
		$currencies = array_key_exists('currency', $rows[0]) ? Items_Service_CsvImport::references($adapter, $clientId, 'currency') : [];
		$manufacturers = array_key_exists('manufacturerid', $rows[0]) ? array_column(Items_Service_CsvImport::references($adapter, $clientId, 'manufacturer'), 'id') : [];
		$attributeDb = (new Items_Model_DbTable_Itematr(['db' => $adapter]))->setClientId($clientId);
		$placeholders = [];
		$options = [];
		$seen = [];
		foreach($rows as $row) {
			$line = $row['_line'];
			$item = $items[$row['parentsku']] ?? null;
			if(!$item) throw new InvalidArgumentException('CSV row '.$line.': unknown parent SKU');
			$itemId = (int)$item['id'];
			if(!isset($placeholders[$itemId])) {
				$placeholders[$itemId] = $attributeValues[$itemId] ?? array_column($attributeDb->getPositions($itemId)->toArray(), 'description', 'title');
				$placeholders[$itemId]['sku'] = $item['sku'];
			}
			$data = Items_Service_CsvImport::placeholders(array_intersect_key($row, $allowed), $placeholders[$itemId]);
			$data = Items_Service_CsvImport::values($data, $columns, $line);
			if(trim($data['title']) === '') throw new InvalidArgumentException('CSV row '.$line.': missing title');
			$data = Items_Service_CsvImport::discount($data, $row['dewawidiscount'] ?? '', $line);
			Items_Service_CsvImport::priceRule($data, $line);
			if(isset($data['currency'])) $data['currency'] = Items_Service_CsvImport::currency($data['currency'], $currencies, $line);
			if(!empty($data['manufacturerid']) && !in_array($data['manufacturerid'], $manufacturers)) throw new InvalidArgumentException('CSV row '.$line.': unknown manufacturer');
			$set = Items_Service_CsvImport::placeholders(['title' => $row['set'] ?? ''], $placeholders[$itemId]);
			Items_Service_CsvImport::values($set, $setColumns, $line);
			$data['set'] = $set['title'];
			$key = $this->importKey($data);
			if(isset($seen[$itemId][$key])) throw new InvalidArgumentException('CSV row '.$line.': duplicate option identity (set, '.(($data['sku'] ?? '') !== '' ? 'sku' : 'title').')');
			$seen[$itemId][$key] = true;
			$options[$itemId][] = array_replace(array_fill_keys(array_keys($allowed), null), ['value' => null], $data);
		}

		return $options;
	}

	public function previewImport(array $options): array
	{
		$result = ['created' => 0, 'updated' => 0, 'replaced' => count($options), 'removed' => 0, 'removedGroups' => 0];
		foreach($options as $itemId => $rows) {
			$plan = $this->importPlan($itemId, $rows);
			foreach($plan['options'] as [$data, $id]) $result[$id ? 'updated' : 'created']++;
			$result['removed'] += count($plan['removed']);
			$result['removedGroups'] += count($plan['removedSets']);
		}
		return $result;
	}

	public function saveImport(array $options, array $identities = []): array
	{
		Items_Service_CsvImport::requireTransaction($this->getAdapter());
		$setDb = (new Items_Model_DbTable_Itemoptset(['db' => $this->getAdapter()]))->setClientId($this->getClientId());
		$result = ['created' => 0, 'updated' => 0, 'replaced' => count($options), 'removed' => 0];
		foreach($options as $itemId => $itemRows) {
			$itemId = $identities[$itemId] ?? $itemId;
			$plan = $this->importPlan($itemId, $itemRows);
			$sets = [];
			foreach($plan['sets'] as $title => $id) {
				$data = ['title' => (string)$title, 'parentid' => $itemId, 'ordering' => count($sets) + 1];
				if($id) $setDb->updatePositionSet($id, $data);
				$sets[$title] = $id ?: (int)$setDb->addPositionSet($data);
			}
			$ordering = 0;
			foreach($plan['options'] as [$data, $id]) {
				$setId = $sets[$data['set']] ?? 0;
				unset($data['set']);
				$data += ['parentid' => $itemId, 'itemid' => $itemId, 'optsetid' => $setId, 'masterid' => null, 'ordering' => ++$ordering];
				if($id) {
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

	protected function importPlan(int $itemId, array $itemRows): array
	{
		$setDb = (new Items_Model_DbTable_Itemoptset(['db' => $this->getAdapter()]))->setClientId($this->getClientId());
		$currentSets = $itemId > 0 ? $setDb->getPositionSets($itemId)->toArray() : [];
		$current = $itemId > 0 ? $this->getPositions($itemId)->toArray() : [];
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
		$sets = []; $used = []; $options = [];
		foreach($itemRows as $data) {
			$title = $data['set'];
			if($title !== '' && !array_key_exists($title, $sets)) {
				$matches = $setsByTitle[$title] ?? [];
				$sets[$title] = count($matches) === 1 ? (int)$matches[0]['id'] : null;
			}
			$matches = $existing[$this->importKey($data)] ?? [];
			$key = $this->importKey(array_replace($data, ['set' => '']));
			if(!$matches && $incomingCounts[$key] === 1 && count($byIdentity[$key] ?? []) === 1) $matches = $byIdentity[$key];
			$id = count($matches) === 1 && !isset($used[(int)$matches[0]['id']]) ? (int)$matches[0]['id'] : null;
			if($id) $used[$id] = $id;
			$options[] = [$data, $id];
		}
		return ['sets' => $sets, 'options' => $options, 'removed' => array_values(array_diff(array_column($current, 'id'), $used)), 'removedSets' => array_values(array_diff(array_column($currentSets, 'id'), array_values($sets)))];
	}

	protected function importKey(array $row): string
	{
		return json_encode([$row['set'] ?? '', ($row['sku'] ?? '') !== '' ? ['sku', $row['sku']] : ['title', $row['title']]]);
	}
}
