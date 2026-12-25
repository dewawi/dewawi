<?php

// Technical comparison of own products with a reference product at one operating point, through a registered selection method.
// It stores nothing and grants no release: "suitable" means that the method calculates a frost-protected point inside the operating
// limits whose capacity covers the demand (stated, otherwise that of the reference). Without a stated point the method's standard
// rating point only ranks similar products and states no suitability for an application. Successors, alternatives and similar
// products are checked with it; stored inquiries, quotes and evidence are never recalculated. Status, brand and series of an own
// article are shown with it; a discontinued or archived article is marked as no longer in the range, never left out or ranked lower.
class Items_Service_SelectionComparison
{
	public const VERSION = 'selection_comparison_v2';
	public const LIMIT = 25;
	// Articles of one technical catalog, the reference included.
	public const CATALOG = 100;
	private const ORDER = ['suitable' => 0, 'insufficient_capacity' => 1, 'operating_limits' => 2, 'frost' => 3, 'not_evaluable' => 4];
	private const OUT_OF_RANGE = ['discontinued', 'archived'];

	public function __construct(private string $method = Items_Service_SelectionMethods::COOLING, private ?Items_Service_SelectionMethods $methods = null) {}

	public function compare(int $reference, array $itemIds, ?array $point = null): array
	{
		$ids = array_values(array_diff(Items_Service_SelectionCandidates::ids($itemIds), [$reference]));
		if($reference < 1 || count($ids) > self::LIMIT) throw new InvalidArgumentException('SELECTION_INPUT');
		$methods = $this->methods ?? new Items_Service_SelectionMethods();
		$result = $methods->implementation($this->method)->comparison(array_merge([$reference], $ids), $point);
		$result['entries'] = $this->labelled($result['entries']);
		$own = $result['entries'][$reference];
		$demand = $result['demand_kW'] ?? ($own['calculated'] ? $own['cooling_capacity_kW'] : null);
		$items = array_map(fn($id) => $this->classify($result['entries'][$id], $demand, $own), $ids);
		usort($items, fn($a, $b) => self::ORDER[$a['status']] <=> self::ORDER[$b['status']] ?: abs($a['deviation_kW'] ?? 0) <=> abs($b['deviation_kW'] ?? 0) ?: $a['itemid'] <=> $b['itemid']);
		return ['version' => self::VERSION, 'method' => Items_Service_SelectionMethods::resolve($this->method), 'method_version' => $result['method_version'], 'ranking' => $result['ranking'],
			'basis' => $point === null ? 'standard_rating_point' : 'operating_point', 'inputs' => $result['inputs'], 'demand_kW' => $demand,
			'demand_basis' => $result['demand_kW'] !== null ? 'stated' : ($demand === null ? null : 'reference'), 'release' => 'not_confirmed',
			'reference' => $this->classify($own, $demand, null), 'items' => $items];
	}

	// Whether the own article belongs to the method's catalog, so similar ones can be looked for.
	public function evaluable(int $reference): bool
	{
		$methods = $this->methods ?? new Items_Service_SelectionMethods();
		return in_array($reference, $methods->implementation($this->method)->catalogIds((new Items_Service_TechnicalDataset())->ownerForRead()), true);
	}

	// Suggestions only: the other articles of the method's catalog, of any manufacturer or brand, whose capacity at the standard
	// rating point comes closest to that of the reference, then those with fewer differing properties. They are never a confirmed
	// compatibility or interchangeability, are not stored and create no relation; articles in $exclude (its relations) are left out.
	public function similar(int $reference, array $exclude = [], int $limit = 10): array
	{
		$methods = $this->methods ?? new Items_Service_SelectionMethods(); $implementation = $methods->implementation($this->method);
		$catalog = $implementation->catalogIds((new Items_Service_TechnicalDataset())->ownerForRead());
		if(count($catalog) > self::CATALOG) throw new RuntimeException(Items_Service_BergcoldAttributes::DISCOVERY_LIMIT, 409);
		$ids = array_values(array_diff($catalog, [$reference], Items_Service_SelectionCandidates::ids($exclude)));
		$result = $implementation->comparison(array_merge([$reference], $ids), null);
		$result['entries'] = $this->labelled($result['entries']);
		$own = $result['entries'][$reference];
		$demand = $own['calculated'] ? $own['cooling_capacity_kW'] : null;
		$items = [];
		if($demand !== null) foreach($ids as $id) if($result['entries'][$id]['calculated']) $items[] = $this->classify($result['entries'][$id], $demand, $own);
		usort($items, fn($a, $b) => abs($a['deviation_kW']) <=> abs($b['deviation_kW']) ?: count($a['differences']) <=> count($b['differences']) ?: $a['itemid'] <=> $b['itemid']);
		return ['version' => self::VERSION, 'method' => Items_Service_SelectionMethods::resolve($this->method), 'method_version' => $result['method_version'], 'basis' => 'standard_rating_point', 'inputs' => $result['inputs'],
			'demand_kW' => $demand, 'demand_basis' => $demand === null ? null : 'reference', 'release' => 'not_confirmed', 'suggestion' => true, 'candidates' => count($ids),
			'reference' => $this->classify($own, $demand, null), 'items' => array_slice($items, 0, $limit)];
	}

	// Status, brand and series of the own articles the method returned, read for display only and in the same owner; a technical
	// method never sees them.
	private function labelled(array $entries): array
	{
		$ids = array_keys(array_filter($entries, fn($entry) => isset($entry['sku'])));
		if(!$ids) return $entries;
		$db = Zend_Db_Table::getDefaultAdapter();
		$labels = $db->fetchAssoc("SELECT i.id, i.lifecycle, b.name AS brand, s.title AS series FROM item i LEFT JOIN brand b ON b.id = i.brandid AND b.clientid = i.clientid AND b.deleted = 0 LEFT JOIN category s ON s.id = i.seriesid AND s.clientid = i.clientid AND s.type = 'series' AND s.deleted = 0 WHERE i.clientid = ? AND i.deleted = 0 AND ".$db->quoteInto('i.id IN (?)', $ids), [(new Items_Service_TechnicalDataset())->ownerForRead()]);
		foreach($ids as $id) if(isset($labels[$id])) $entries[$id] += ['lifecycle' => (string)$labels[$id]['lifecycle'], 'brand' => $labels[$id]['brand'], 'series' => $labels[$id]['series']];
		return $entries;
	}

	private function classify(array $entry, ?float $demand, ?array $reference): array
	{
		$out = array_diff_key($entry, ['calculated' => true, 'limit' => true]);
		if(isset($entry['lifecycle'])) $out['in_range'] = !in_array($entry['lifecycle'], self::OUT_OF_RANGE, true);
		if(!$entry['calculated']) return $out + ['status' => $entry['limit'] ?? 'not_evaluable'];
		if($demand === null) { $out['reasons'][] = 'reference_not_evaluable'; return $out + ['status' => 'not_evaluable']; }
		$deviation = $entry['cooling_capacity_kW'] - $demand;
		$covered = Items_Service_TechnicalJson::compareDecimal(json_encode((float)$entry['cooling_capacity_kW'], JSON_THROW_ON_ERROR), json_encode($demand, JSON_THROW_ON_ERROR)) >= 0;
		$out += ['status' => $covered ? 'suitable' : 'insufficient_capacity', 'deviation_kW' => $deviation, 'deviation_percent' => $deviation / $demand * 100];
		// Properties of the method that differ from the reference (for example another refrigerant or compressor count).
		if($reference !== null && $reference['calculated']) $out['differences'] = array_keys(array_filter($entry['properties'], fn($value, $key) => $value !== $reference['properties'][$key], ARRAY_FILTER_USE_BOTH));
		return $out;
	}
}
