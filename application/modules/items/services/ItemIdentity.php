<?php

// The items of a tenant that rows of a manufacturer's file name (Q4): by the own item number, else by the manufacturer part
// number of the given manufacturer, current or former. A row is unique, new (no item), ambiguous (several items) or a
// conflict (its numbers name different items, the item belongs to another manufacturer, or its GTIN differs); only a unique
// row names an item, nothing is ever chosen. Where asked ($model), a row its numbers name no item of may name one by its model
// name (alias type model) among the manufacturer's items, of one series if given (KO VM-160); a row with a model name instead
// of numbers ('model', P-C) names an item that way only. Rows without an item may carry
// the number of another manufacturer's items:
// elsewhere() names those manufacturers, so the chosen manufacturer can be checked. Reads only; inside an import transaction
// the caller passes its lock.
// A row that names no item exactly may name one by the same number written otherwise (P-E), the same for every manufacturer:
// case, spaces and the separators - . / _ do not count, nor footnote stars at the end, leading zeros of a number of digits
// only or a '.0' after it (as a spreadsheet drops or adds them); 'A0123' stays another number than 'A123'. This reads the
// current and former numbers (and model names) of the manufacturer once, names an item only if exactly one fits ('via'
// normalized, 'from' the stored number) and never cuts off a suffix: a number that differs only by its last part, or another
// item's supplier number, is only a hint of a row without item ('similar', 'supplier').
class Items_Service_ItemIdentity
{
	private const CHUNK = 500;

	public function __construct(private Zend_Db_Adapter_Abstract $db, private int $clientId) {}

	// $rows (key => sku, manufacturersku, gtin, optional model, all trimmed) to key => ['state' => unique|new|ambiguous|conflict, 'itemid' for
	// unique and conflict, 'items' (ids) for ambiguous, 'reason' (identity|manufacturer|gtin) for conflict]; 'items' holds the
	// read items by id, 'hinted' the items the hints name (id => id, sku, title), 'keys' the numbers found (for a fingerprint
	// of what was read). $model (['series' => id or null]) also reads model names, only for rows whose numbers name no item.
	// A row found by its number written otherwise has 'via' normalized (and 'from', the stored number, for one item); a new
	// row may have 'similar' or 'supplier' (an item id) as a hint.
	public function resolve(array $rows, int $manufacturer, string $lock = '', ?array $model = null): array
	{
		[$items, $bySku, $byNumber] = $this->candidates($rows, $manufacturer, $lock);
		$numbers = static function(array $row) use ($bySku, $byNumber): array {
			$skuHits = ($row['sku'] ?? '') === '' ? [] : ($bySku[mb_strtolower($row['sku'])] ?? []);
			$numberHits = ($row['manufacturersku'] ?? '') === '' ? [] : ($byNumber[mb_strtolower($row['manufacturersku'])] ?? []);
			return [$skuHits, $numberHits];
		};
		// The model name of a row: its model, else its manufacturer number, else its item number.
		$name = static fn(array $row): string => trim((string)(($row['model'] ?? '') !== '' ? $row['model'] : (($row['manufacturersku'] ?? '') !== '' ? $row['manufacturersku'] : ($row['sku'] ?? ''))));
		$byModel = [];
		if($model !== null) {
			$names = [];
			foreach($rows as $row) if($numbers($row) === [[], []] && ($text = $name($row)) !== '') $names[] = $text;
			foreach(array_chunk(array_values(array_unique($names)), self::CHUNK) as $chunk) {
				foreach($this->db->fetchAll($this->db->quoteInto('SELECT i.id, i.sku, i.title, i.manufacturerid, i.manufacturersku, i.gtin, i.currency, a.value AS hit FROM itemalias a JOIN item i ON i.clientid = a.clientid AND i.id = a.itemid AND i.deleted = 0'
					.' WHERE a.clientid = '.$this->clientId." AND a.deleted = 0 AND a.type = 'model' AND i.manufacturerid = ".$manufacturer.(($model['series'] ?? null) === null ? '' : ' AND i.seriesid = '.(int)$model['series']).' AND a.value IN (?)', $chunk).$lock) as $row) {
					$hit = mb_strtolower(trim($row['hit']));
					unset($row['hit']);
					$items[(int)$row['id']] = $row;
					$byModel[$hit][] = (int)$row['id'];
				}
			}
			foreach($byModel as &$ids) { $ids = array_values(array_unique($ids)); sort($ids); }
			unset($ids);
			ksort($byModel);
		}
		// Only rows that name no item exactly are read again by their numbers written otherwise.
		$open = array_filter($rows, static fn(array $row): bool => $numbers($row) === [[], []] && !isset($byModel[mb_strtolower($name($row))]));
		$spelled = $open ? $this->spelled($open, $manufacturer, $lock, $model, $name) : ['numbers' => [], 'models' => [], 'similar' => [], 'supplier' => []];
		$found = array_values(array_unique(array_merge(...array_map(static fn(array $map): array => array_merge([], ...array_values(array_map('array_keys', $map))), [$spelled['numbers'], $spelled['models']]))));
		$items += $found ? $this->items(array_diff($found, array_keys($items)), $lock) : [];
		$results = [];
		foreach($rows as $key => $row) {
			[$skuHits, $numberHits] = $numbers($row);
			$hits = $skuHits ?: $numberHits ?: ($byModel[mb_strtolower($name($row))] ?? []);
			$via = [];
			// The number written otherwise: the manufacturer number of the row, else its model name.
			foreach($hits ? [] : [['numbers', (string)($row['manufacturersku'] ?? '')], ['models', $model === null ? '' : $name($row)]] as [$map, $text]) {
				$stored = $text === '' ? [] : ($spelled[$map][self::normal($text)] ?? []);
				if(!$stored) continue;
				$hits = array_keys($stored);
				$via = ['via' => 'normalized'] + (count($stored) === 1 ? ['from' => reset($stored)] : []);
				break;
			}
			if(!$hits) { $results[$key] = ['state' => 'new'] + self::hint($row, $spelled); continue; }
			if(count($hits) > 1) { $results[$key] = ['state' => 'ambiguous', 'items' => $hits] + $via; continue; }
			$item = $items[$hits[0]];
			$gtin = $row['gtin'] ?? '';
			$reason = match(true) {
				$skuHits && $numberHits && !in_array($hits[0], $numberHits, true) => 'identity',
				(int)$item['manufacturerid'] > 0 && (int)$item['manufacturerid'] !== $manufacturer => 'manufacturer',
				$gtin !== '' && trim((string)$item['gtin']) !== '' && ltrim($gtin, '0') !== ltrim(trim((string)$item['gtin']), '0') => 'gtin',
				default => null,
			};
			$results[$key] = ($reason === null ? ['state' => 'unique', 'itemid' => $hits[0]] : ['state' => 'conflict', 'itemid' => $hits[0], 'reason' => $reason]) + $via;
		}
		ksort($items);
		// The numbers written otherwise join the fingerprint only where they were read, so other lists keep theirs.
		$normalized = array_filter(['numbers' => $spelled['numbers'], 'models' => $spelled['models']]);
		// The items a hint names, by number and title only: they are not read as items of the rows.
		$hinted = array_values(array_unique(array_filter(array_merge(array_column($results, 'similar'), array_column($results, 'supplier')))));
		$hinted = $hinted ? $this->db->fetchAssoc($this->db->quoteInto('SELECT i.id, i.sku, i.title FROM item i WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.id IN (?) ORDER BY i.id', $hinted)) : [];
		return ['results' => $results, 'items' => $items, 'hinted' => $hinted, 'keys' => array_merge($model === null ? [$bySku, $byNumber] : [$bySku, $byNumber, $byModel], $normalized ? [$normalized] : [])];
	}

	// A number for comparing: without case, spaces, the separators - . / _ and footnote stars at the end; a number of digits
	// only without its leading zeros and a '.0' after it.
	public static function normal(string $number): string
	{
		$plain = preg_replace('/[\s\-.\/_\x{2010}-\x{2015}]+/u', '', preg_replace('/^(\d+)\.0+$|\s*\*+$/', '$1', mb_strtolower(trim($number))));
		return $plain !== '' && ctype_digit($plain) ? (ltrim($plain, '0') ?: '0') : $plain;
	}

	// A number without its last part after a separator ('KV-002-R32' to 'KV-002'), '' if it has none.
	private static function base(string $number): string
	{
		$base = preg_replace('/[\s\-.\/_\x{2010}-\x{2015}]+[^\s\-.\/_\x{2010}-\x{2015}]*$/u', '', trim($number));
		return $base === trim($number) ? '' : self::normal($base);
	}

	// The hint of a row without item: the one item whose number differs only by a last part, else the one item whose supplier
	// number the row carries (only for who may see purchase data).
	private static function hint(array $row, array $spelled): array
	{
		$number = trim((string)($row['manufacturersku'] ?? ''));
		if($number === '') return [];
		$similar = array_unique(array_merge($spelled['similar']['base'][self::base($number)] ?? [], $spelled['similar']['longer'][self::normal($number)] ?? []));
		if(count($similar) === 1) return ['similar' => reset($similar)];
		$supplier = $spelled['supplier'][mb_strtolower($number)] ?? [];
		return count($supplier) === 1 ? ['supplier' => $supplier[0]] : [];
	}

	// The current and former numbers (and with $model the model names) of the manufacturer's items, read once and compared
	// written as normal(): normalized number => [item id => stored number]; the hints of the rows that stay without item.
	private function spelled(array $rows, int $manufacturer, string $lock, ?array $model, callable $name): array
	{
		$wanted = $bases = $names = [];
		foreach($rows as $row) {
			$number = trim((string)($row['manufacturersku'] ?? ''));
			if($number !== '' && ($key = self::normal($number)) !== '') { $wanted[$key] = true; if(($base = self::base($number)) !== '') $bases[$base] = true; }
			if($model !== null && ($key = self::normal($name($row))) !== '') $names[$key] = true;
		}
		$numbers = $models = [];
		$similar = ['base' => [], 'longer' => []];
		$scan = function(string $sql, callable $each) use ($lock): void {
			$statement = $this->db->query($sql.$lock);
			while($row = $statement->fetch(Zend_Db::FETCH_NUM)) $each((int)$row[0], (string)$row[1]);
		};
		if($wanted) {
			$each = static function(int $id, string $stored) use ($wanted, $bases, &$numbers, &$similar): void {
				$key = self::normal($stored);
				if(isset($wanted[$key])) $numbers[$key][$id] = $stored;
				if(isset($bases[$key])) $similar['base'][$key][] = $id;
				if(($base = self::base($stored)) !== '' && isset($wanted[$base])) $similar['longer'][$base][] = $id;
			};
			$scan('SELECT i.id, i.manufacturersku FROM item i WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.manufacturerid = '.$manufacturer." AND i.manufacturersku <> ''", $each);
			$scan('SELECT a.itemid, a.value FROM itemalias a JOIN item i ON i.clientid = a.clientid AND i.id = a.itemid AND i.deleted = 0 WHERE a.clientid = '.$this->clientId
				." AND a.deleted = 0 AND a.type = 'manufacturersku' AND i.manufacturerid = ".$manufacturer, $each);
		}
		if($names) $scan('SELECT a.itemid, a.value FROM itemalias a JOIN item i ON i.clientid = a.clientid AND i.id = a.itemid AND i.deleted = 0 WHERE a.clientid = '.$this->clientId
			." AND a.deleted = 0 AND a.type = 'model' AND i.manufacturerid = ".$manufacturer.(($model['series'] ?? null) === null ? '' : ' AND i.seriesid = '.(int)$model['series']),
			static function(int $id, string $stored) use ($names, &$models): void { if(isset($names[$key = self::normal($stored)])) $models[$key][$id] = $stored; });
		foreach([&$numbers, &$models] as &$map) { foreach($map as &$ids) ksort($ids); unset($ids); ksort($map); }
		unset($map);
		foreach($similar as &$map) foreach($map as &$ids) { $ids = array_values(array_unique($ids)); sort($ids); }
		unset($map, $ids);
		// A supplier number is purchase data: only who may see purchase prices learns which item carries it.
		$supplier = [];
		$plain = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string)($row['manufacturersku'] ?? '')), $rows), 'strlen')));
		if($plain && DEEC_Permission::purchasePrices('view')) foreach(array_chunk($plain, self::CHUNK) as $chunk) {
			foreach($this->db->fetchAll($this->db->quoteInto('SELECT DISTINCT s.itemid, s.suppliersku FROM itemsupplier s JOIN item i ON i.clientid = s.clientid AND i.id = s.itemid AND i.deleted = 0 WHERE s.clientid = '.$this->clientId
				.' AND s.deleted = 0 AND s.suppliersku IN (?)', $chunk)) as $row) $supplier[mb_strtolower(trim($row['suppliersku']))][] = (int)$row['itemid'];
		}
		foreach($supplier as &$ids) { $ids = array_values(array_unique($ids)); sort($ids); }
		unset($ids);
		return ['numbers' => $numbers, 'models' => $models, 'similar' => $similar, 'supplier' => $supplier];
	}

	// The rows of the given items of the tenant, as the matching reads them.
	private function items(array $ids, string $lock): array
	{
		$items = [];
		foreach(array_chunk(array_values($ids), self::CHUNK) as $chunk) {
			foreach($this->db->fetchAll($this->db->quoteInto('SELECT i.id, i.sku, i.title, i.manufacturerid, i.manufacturersku, i.gtin, i.currency FROM item i WHERE i.clientid = '.$this->clientId.' AND i.deleted = 0 AND i.id IN (?)', $chunk).$lock) as $row) $items[(int)$row['id']] = $row;
		}
		return $items;
	}

	// The other manufacturers of the tenant whose items carry one of the given manufacturer part numbers, current or former,
	// also written otherwise (normal()) (manufacturer id => name).
	public function elsewhere(array $numbers, int $manufacturer): array
	{
		$wanted = array_fill_keys(array_filter(array_map([self::class, 'normal'], $numbers), 'strlen'), true);
		if(!$wanted) return [];
		$ids = [];
		foreach(['SELECT i.manufacturerid, i.manufacturersku FROM item i WHERE i.clientid = '.$this->clientId." AND i.deleted = 0 AND i.manufacturersku <> ''",
			'SELECT i.manufacturerid, a.value FROM itemalias a JOIN item i ON i.clientid = a.clientid AND i.id = a.itemid AND i.deleted = 0 WHERE a.clientid = '.$this->clientId." AND a.deleted = 0 AND a.type = 'manufacturersku'"] as $sql) {
			$statement = $this->db->query($sql.' AND i.manufacturerid <> '.$manufacturer.' AND i.manufacturerid > 0');
			while($row = $statement->fetch(Zend_Db::FETCH_NUM)) if(isset($wanted[self::normal((string)$row[1])])) $ids[(int)$row[0]] = true;
		}
		$found = $ids ? $this->db->fetchPairs($this->db->quoteInto('SELECT m.id, m.name FROM manufacturer m WHERE m.clientid = '.$this->clientId.' AND m.deleted = 0 AND m.id IN (?)', array_keys($ids))) : [];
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
