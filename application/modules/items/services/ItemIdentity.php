<?php

// The items of a tenant that rows of a manufacturer's file name (Q4): by the own item number, else by the manufacturer part
// number of the given manufacturer, current or former. A row is unique, new (no item), ambiguous (several items) or a
// conflict (its numbers name different items, the item belongs to another manufacturer, or its GTIN differs); only a unique
// row names an item, nothing is ever chosen. Where asked ($model), a row its numbers name no item of may name one by its model
// name (alias type model) among the manufacturer's items, of one series if given (KO VM-160). Rows without an item may carry
// the number of another manufacturer's items:
// elsewhere() names those manufacturers, so the chosen manufacturer can be checked. Reads only; inside an import transaction
// the caller passes its lock.
class Items_Service_ItemIdentity
{
	private const CHUNK = 500;

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId) {}

	// $rows (key => sku, manufacturersku, gtin, all trimmed) to key => ['state' => unique|new|ambiguous|conflict, 'itemid' for
	// unique and conflict, 'items' (ids) for ambiguous, 'reason' (identity|manufacturer|gtin) for conflict]; 'items' holds the
	// read items by id, 'keys' the numbers found (for a fingerprint of what was read). $model (['series' => id or null]) also
	// reads model names, only for rows whose numbers name no item.
	public function resolve(array $rows, int $manufacturer, string $lock = '', ?array $model = null): array
	{
		[$items, $bySku, $byNumber] = $this->candidates($rows, $manufacturer, $lock);
		$numbers = static function(array $row) use ($bySku, $byNumber): array {
			$skuHits = ($row['sku'] ?? '') === '' ? [] : ($bySku[mb_strtolower($row['sku'])] ?? []);
			$numberHits = ($row['manufacturersku'] ?? '') === '' ? [] : ($byNumber[mb_strtolower($row['manufacturersku'])] ?? []);
			return [$skuHits, $numberHits];
		};
		$byModel = [];
		if($model !== null) {
			$names = [];
			foreach($rows as $row) if($numbers($row) === [[], []] && ($name = (string)(($row['manufacturersku'] ?? '') !== '' ? $row['manufacturersku'] : ($row['sku'] ?? ''))) !== '') $names[] = $name;
			foreach(array_chunk(array_values(array_unique($names)), self::CHUNK) as $chunk) {
				foreach($this->db->fetchAll($this->db->quoteInto('SELECT i.id, i.sku, i.title, i.manufacturerid, i.manufacturersku, i.gtin, i.currency, a.value AS hit FROM itemalias a JOIN item i ON i.clientid = a.clientid AND i.id = a.itemid AND i.deleted = 0'
					.' WHERE a.clientid = '.$this->clientId." AND a.deleted = 0 AND a.type = 'model' AND i.manufacturerid = ".$manufacturer.(($model['series'] ?? null) === null ? '' : ' AND i.seriesid = '.(int)$model['series']).' AND a.value IN (?)', $chunk).$lock) as $row) {
					$name = mb_strtolower(trim($row['hit']));
					unset($row['hit']);
					$items[(int)$row['id']] = $row;
					$byModel[$name][] = (int)$row['id'];
				}
			}
			foreach($byModel as &$ids) { $ids = array_values(array_unique($ids)); sort($ids); }
			unset($ids);
			ksort($byModel);
		}
		$results = [];
		foreach($rows as $key => $row) {
			[$skuHits, $numberHits] = $numbers($row);
			$name = mb_strtolower(trim((string)(($row['manufacturersku'] ?? '') !== '' ? $row['manufacturersku'] : ($row['sku'] ?? ''))));
			$hits = $skuHits ?: $numberHits ?: ($byModel[$name] ?? []);
			if(!$hits) { $results[$key] = ['state' => 'new']; continue; }
			if(count($hits) > 1) { $results[$key] = ['state' => 'ambiguous', 'items' => $hits]; continue; }
			$item = $items[$hits[0]];
			$gtin = $row['gtin'] ?? '';
			$reason = match(true) {
				$skuHits && $numberHits && !in_array($hits[0], $numberHits, true) => 'identity',
				(int)$item['manufacturerid'] > 0 && (int)$item['manufacturerid'] !== $manufacturer => 'manufacturer',
				$gtin !== '' && trim((string)$item['gtin']) !== '' && ltrim($gtin, '0') !== ltrim(trim((string)$item['gtin']), '0') => 'gtin',
				default => null,
			};
			$results[$key] = $reason === null ? ['state' => 'unique', 'itemid' => $hits[0]] : ['state' => 'conflict', 'itemid' => $hits[0], 'reason' => $reason];
		}
		ksort($items);
		return ['results' => $results, 'items' => $items, 'keys' => $model === null ? [$bySku, $byNumber] : [$bySku, $byNumber, $byModel]];
	}

	// The other manufacturers of the tenant whose items carry one of the given manufacturer part numbers, current or former
	// (manufacturer id => name).
	public function elsewhere(array $numbers, int $manufacturer): array
	{
		$found = [];
		foreach(array_chunk(array_values(array_unique(array_filter($numbers, 'strlen'))), self::CHUNK) as $chunk) {
			$found += $this->db->fetchPairs($this->db->quoteInto('SELECT m.id, m.name FROM item i JOIN manufacturer m ON m.clientid = i.clientid AND m.id = i.manufacturerid AND m.deleted = 0'
				.' WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.manufacturerid <> '.$manufacturer.' AND (i.manufacturersku IN (?)', $chunk)
				.$this->db->quoteInto(" OR i.id IN (SELECT a.itemid FROM itemalias a WHERE a.clientid = i.clientid AND a.deleted = 0 AND a.type = 'manufacturersku' AND a.value IN (?)))", $chunk));
		}
		ksort($found);
		return $found;
	}

	// Items of the tenant a row may name: by item number, or by the manufacturer's current or former manufacturer number.
	private function candidates(array $rows, int $manufacturer, string $lock): array
	{
		$items = []; $bySku = []; $byNumber = [];
		$columns = 'i.id, i.sku, i.title, i.manufacturerid, i.manufacturersku, i.gtin, i.currency';
		foreach(['sku', 'manufacturersku'] as $field) {
			$values = array_values(array_unique(array_filter(array_map(static fn($row) => (string)($row[$field] ?? ''), $rows), 'strlen')));
			foreach(array_chunk($values, self::CHUNK) as $chunk) {
				$found = $field === 'sku'
					? $this->db->fetchAll($this->db->quoteInto('SELECT '.$columns.', i.sku AS hit FROM item i WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.sku IN (?)', $chunk).$lock)
					: array_merge($this->db->fetchAll($this->db->quoteInto('SELECT '.$columns.', i.manufacturersku AS hit FROM item i WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.manufacturerid = '.$manufacturer.' AND i.manufacturersku IN (?)', $chunk).$lock),
						$this->db->fetchAll($this->db->quoteInto('SELECT '.$columns.', a.value AS hit FROM itemalias a JOIN item i ON i.clientid = a.clientid AND i.id = a.itemid AND i.deleted = 0 WHERE a.clientid = '.$this->clientId." AND a.deleted = 0 AND a.type = 'manufacturersku' AND i.manufacturerid = ".$manufacturer.' AND a.value IN (?)', $chunk).$lock));
				foreach($found as $row) {
					$key = mb_strtolower(trim($row['hit']));
					unset($row['hit']);
					$id = (int)$row['id'];
					$items[$id] = $row;
					if($field === 'sku') $bySku[$key][] = $id; else $byNumber[$key][] = $id;
				}
			}
		}
		foreach([&$bySku, &$byNumber] as &$map) foreach($map as &$ids) { $ids = array_values(array_unique($ids)); sort($ids); }
		unset($map, $ids);
		ksort($bySku);
		ksort($byNumber);
		return [$items, $bySku, $byNumber];
	}
}
