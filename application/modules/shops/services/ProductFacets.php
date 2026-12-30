<?php

// Technical filters and the product comparison of a website category (PD-02 B-P6, PIM-132 K4). A value counts only when
// the template line of its key allows filtering or comparing (Items_Service_AttributeFacets), its attribute is shown on
// the website, it has the line's data type, a number is in canonical form with a unit that converts to the line's unit
// within the same quantity (Items_Service_AttributeUnits), and its condition, if any, is public
// (Items_Service_AttributeConditions::published()) and of the kind a line requires. Values under a condition form their
// own filter and row, labelled with the public wording of the condition; conditions with the same wording are one row
// only when they describe the same operating point, otherwise their values are "not comparable" and never a filter
// value, like any other public value of the key that does not count. Without definitions there are no filters.
class Shops_Service_ProductFacets
{
	public const COMPARE_LIMIT = 4;
	public const DATATYPES = ['number', 'boolean', 'enum'];
	// The longest filter input taken from a query; longer ones are ignored like an unknown filter.
	private const INPUT_LENGTH = 64;

	public function __construct(private int $clientId) {}

	// The filters and comparison rows the items allow and their values: ['facets' => [facet => definition], 'values' =>
	// [itemid => [facet => value]], 'invalid' => [itemid => [attrkey => true]]]. A facet is the attribute key, or under a
	// condition the key and a hash of the public wording of the condition, so a page carries nothing internal.
	public function read(array $itemIds): array
	{
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		$definitions = $itemIds ? array_filter(Items_Service_AttributeFacets::definitions($itemIds), static fn(array $line): bool =>
			($line['filterable'] || $line['comparable']) && in_array($line['datatype'], self::DATATYPES, true) && ($line['datatype'] !== 'number' || (string)$line['unitcode'] !== '')) : [];
		if (!$definitions) return ['facets' => [], 'values' => [], 'invalid' => []];
		$db = Zend_Db_Table::getDefaultAdapter();
		$rows = $db->fetchAll('SELECT a.parentid AS itemid, a.attrkey, a.datatype, a.value, a.unitcode, a.conditionid FROM itematr a'
			. ' LEFT JOIN itematrset s ON s.id = a.atrsetid AND s.parentid = a.parentid AND s.clientid = a.clientid AND s.deleted = 0'
			. ' WHERE a.clientid = ? AND a.deleted = 0 AND a.parentid IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ') AND a.attrkey IN (' . implode(',', array_fill(0, count($definitions), '?')) . ')'
			. ' AND ' . Items_Service_AttributeVisibility::where('website', 'a', 's') . ' ORDER BY a.parentid, a.attrkey, a.id',
			array_merge([$this->clientId], $itemIds, array_map('strval', array_keys($definitions))));
		// Conditions only through their public reader, worded in the language of the site (VM-93); a condition it does not
		// return makes its value not count.
		$conditionIds = array_values(array_unique(array_filter(array_map(static fn(array $row): int => (int)$row['conditionid'], $rows))));
		$conditions = $conditionIds ? Items_Service_AttributeConditions::published($conditionIds, Zend_Registry::get('SiteContext')->getLanguage()) : [];
		$facets = $values = $invalid = $seen = $points = [];
		foreach ($rows as $row) {
			$key = (string)$row['attrkey']; $line = $definitions[$key]; $item = (int)$row['itemid'];
			$condition = $row['conditionid'] === null ? null : ($conditions[(int)$row['conditionid']] ?? false);
			$value = $condition === false ? null : $this->value($row, $line, $condition);
			if ($value === null) { $invalid[$item][$key] = true; continue; }
			// The key hashes the main-language wording, so a filter link stays the same in every language of the site.
			$facet = $condition === null ? $key : $key . '@' . substr(hash('sha256', $condition['facettext']), 0, 12);
			if ($condition !== null) $points[$facet][(string)($condition['point'] ?? 'id' . (int)$row['conditionid'])][] = $item;
			// Several values of one key and condition (instances) are ambiguous for a filter and a comparison.
			if (isset($seen[$item][$facet])) { unset($values[$item][$facet]); $invalid[$item][$key] = true; continue; }
			$seen[$item][$facet] = true; $values[$item][$facet] = $value;
			$facets[$facet] ??= $line + ['key' => $key, 'condition' => $condition === null ? null : Items_Service_AttributeConditions::publicText($condition)];
		}
		// The same wording for different operating points is ambiguous: none of its values counts.
		foreach ($points as $facet => $found) {
			if (count($found) < 2) continue;
			foreach (array_merge(...array_values($found)) as $item) { unset($values[$item][$facet]); $invalid[$item][$facets[$facet]['key']] = true; }
			unset($facets[$facet]);
		}
		// The label of a line in the language of the site (VM-187), by the key; the template line stays its one source (E4).
		$titles = $facets ? Items_Service_AttributeTitles::titles($this->clientId, Zend_Registry::get('SiteContext')->getLanguage(), array_unique(array_column($facets, 'key')), []) : [];
		foreach ($facets as &$shown) $shown['label'] = Items_Service_AttributeTitles::attribute($titles, $shown['key'], (string)$shown['label']);
		unset($shown);
		$order = array_flip(array_keys($definitions));
		uksort($facets, static fn(string $a, string $b): int => $order[$facets[$a]['key']] <=> $order[$facets[$b]['key']] ?: strnatcasecmp((string)$facets[$a]['condition'], (string)$facets[$b]['condition']));
		return ['facets' => $facets, 'values' => $values, 'invalid' => $invalid];
	}

	// The filter choices of the items: a range of a number, yes of a boolean, the options of an enum, each only when it
	// separates the items.
	public function options(array $read): array
	{
		$options = [];
		foreach ($read['facets'] as $facet => $line) {
			if (!$line['filterable']) continue;
			$found = array_values(array_filter(array_map(static fn(array $item) => $item[$facet] ?? null, $read['values']), static fn($value): bool => $value !== null));
			if (count($found) < 2) continue;
			if ($line['datatype'] === 'number') {
				usort($found, [Items_Service_TechnicalJson::class, 'compareDecimal']);
				if (Items_Service_TechnicalJson::compareDecimal($found[0], end($found)) < 0) $options[$facet] = ['min' => $found[0], 'max' => end($found)];
			} elseif ($line['datatype'] === 'boolean') {
				if (in_array('1', $found, true)) $options[$facet] = ['yes' => count(array_keys($found, '1', true))];
			} else {
				$counts = array_count_values($found);
				uksort($counts, fn($a, $b): int => strnatcasecmp($this->label($line, (string)$a), $this->label($line, (string)$b)));
				if (count($counts) > 1) $options[$facet] = ['values' => $counts];
			}
		}
		return $options;
	}

	// The active filters of a query (f[facet][min|max], f[facet] = 1, f[facet][] = option); unknown facets and invalid
	// inputs are left out, never an error.
	public function filters($query, array $options): array
	{
		$filters = [];
		if (!is_array($query)) return $filters;
		foreach ($options as $facet => $option) {
			$input = $query[$facet] ?? null;
			if ($input === null) continue;
			if (isset($option['min'])) {
				$range = [];
				foreach (['min', 'max'] as $bound) {
					$text = is_array($input) && is_string($input[$bound] ?? null) ? str_replace([' ', ','], ['', '.'], trim($input[$bound])) : '';
					if ($text !== '' && strlen($text) <= self::INPUT_LENGTH && preg_match(Items_Service_AttributeIdentity::NUMBER, ltrim($text, '+'))) $range[$bound] = ltrim($text, '+');
				}
				if ($range) $filters[$facet] = $range;
			} elseif (isset($option['yes'])) {
				if ($input === '1') $filters[$facet] = ['yes' => true];
			} else {
				$chosen = is_array($input) ? array_values(array_intersect(array_map('strval', array_keys($option['values'])), array_filter($input, 'is_string'))) : [];
				if ($chosen) $filters[$facet] = ['values' => $chosen];
			}
		}
		return $filters;
	}

	// The items, in their order, whose values satisfy every active filter; an item without a value of a filter is left out.
	public function match(array $itemIds, array $read, array $filters): array
	{
		return array_values(array_filter(array_map('intval', $itemIds), function(int $item) use ($read, $filters): bool {
			foreach ($filters as $facet => $filter) {
				$value = $read['values'][$item][$facet] ?? null;
				if ($value === null) return false;
				if (isset($filter['min']) && Items_Service_TechnicalJson::compareDecimal($value, $filter['min']) < 0) return false;
				if (isset($filter['max']) && Items_Service_TechnicalJson::compareDecimal($value, $filter['max']) > 0) return false;
				if (isset($filter['yes']) && $value !== '1') return false;
				if (isset($filter['values']) && !in_array($value, $filter['values'], true)) return false;
			}
			return true;
		}));
	}

	// Comparison rows of the items: each comparable facet with a value for at least one of them; a cell holds the value,
	// 'not_comparable' for a public value that does not count, or null without a value.
	public function compare(array $itemIds, array $read): array
	{
		$rows = [];
		foreach ($read['facets'] as $facet => $line) {
			if (!$line['comparable']) continue;
			$cells = [];
			foreach ($itemIds as $item) $cells[(int)$item] = $read['values'][(int)$item][$facet] ?? (isset($read['invalid'][(int)$item][$line['key']]) ? 'not_comparable' : null);
			if (array_filter($cells, static fn($cell): bool => $cell !== null && $cell !== 'not_comparable')) $rows[$facet] = ['line' => $line, 'cells' => $cells];
		}
		return $rows;
	}

	// The text a customer sees for a value: the label of an enum code, otherwise the value itself.
	private function label(array $line, string $value): string
	{
		return $line['datatype'] === 'enum' ? (string)($line['allowed'][$value] ?? $value) : $value;
	}

	// The value of a row in the unit of its line, or null when it does not count.
	private function value(array $row, array $line, ?array $condition): ?string
	{
		$value = (string)$row['value'];
		if ($row['datatype'] !== $line['datatype']) return null;
		if ((string)($line['conditionkind'] ?? '') !== '' && ($condition['kind'] ?? null) !== $line['conditionkind']) return null;
		if ($line['datatype'] === 'boolean') return in_array($value, ['0', '1'], true) ? $value : null;
		if ($line['datatype'] === 'enum') return $value !== '' && ($line['allowed'] === null || array_key_exists($value, $line['allowed'])) ? $value : null;
		$unit = (string)$row['unitcode'];
		if (!preg_match(Items_Service_AttributeIdentity::NUMBER, $value) || $unit === '') return null;
		if ($unit === $line['unitcode']) return $value;
		return Items_Service_AttributeUnits::convertible($unit, $line['unitcode']) ? Items_Service_AttributeUnits::convert($value, $unit, $line['unitcode']) : null;
	}
}
