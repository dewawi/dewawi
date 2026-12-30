<?php

// The technical attributes of public items for the product page, the product feed and the structured data (VM-92), from
// one reader. sets() gives what the product page shows: groups with a title, values the website shows
// (Items_Service_AttributeVisibility) at released reference conditions with their public wording. published() keeps of
// those only what the feed and the structured data carry: values the channel feed shows, with the check their origin
// requires (reviewed()) and without contradiction (Items_Service_ProductChecks::contradicting(), K6). Neither ever
// carries keys, origins, sources or the parameters of a condition.
class Shops_Service_ProductProperties
{
	// Items per read of the product feed.
	public const BATCH = 500;

	// UN/CEFACT Recommendation 20 codes of the units of Items_Service_AttributeUnits, only where the code is certain; a
	// unit without one has its symbol only.
	public const UNIT_CODES = ['W' => 'WTT', 'kW' => 'KWT', 'kWh' => 'KWH', 'degC' => 'CEL', 'K' => 'KEL', 'Pa' => 'PAL', 'kPa' => 'KPA', 'bar' => 'BAR',
		'm3_h' => 'MQH', 'l_s' => 'G51', 'l_min' => 'L2', 'kg_h' => 'E93', 'kg_s' => 'KGS', 'kg' => 'KGM', 'g' => 'GRM', 'mm' => 'MMT', 'm' => 'MTR',
		'm2' => 'MTK', 'l' => 'LTR', 'm3' => 'MTQ', 'V' => 'VLT', 'A' => 'AMP', 'Hz' => 'HTZ', 'rpm' => 'RPM', 'percent' => 'P1'];

	// The longest group, name and value Google Merchant Center takes in a product detail; a longer one is left out, not cut.
	public const DETAIL_LENGTHS = ['section' => 140, 'name' => 140, 'value' => 1000];

	// [itemid => [['title' => group title, 'visibility' => group level, 'attributes' => [id => row + 'condition']]]] in the
	// order of the page, titles in the language of the site; an item without groups has one empty group without title, as
	// the page always had.
	public static function sets(array $itemIds): array
	{
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		$groups = $values = [];
		foreach ((new Shops_Model_DbTable_Itematrset())->getItemsPositionSets($itemIds) as $group) $groups[(int)$group['parentid']][] = $group;
		foreach ((new Shops_Model_DbTable_Itematr())->getItemsPositions($itemIds) as $value) $values[(int)$value['parentid']][] = $value;

		$sets = [];
		foreach ($itemIds as $itemId) {
			if (empty($groups[$itemId])) { $sets[$itemId] = [['title' => '', 'attributes' => []]]; continue; }
			$sets[$itemId] = [];
			foreach ($groups[$itemId] as $group) {
				if (!$group['title']) continue;
				// The values of the group that the website shows; a group without any is no heading.
				$attributes = [];
				foreach ($values[$itemId] ?? [] as $value) {
					if ($group['id'] == $value['atrsetid'] && Items_Service_AttributeVisibility::visible('website', $value, $group)) $attributes[$value['id']] = $value;
				}
				if ($attributes) $sets[$itemId][] = ['title' => $group['title'], 'visibility' => $group['visibility'] ?? null, 'clientid' => (int)$group['clientid'], 'attributes' => $attributes];
			}
		}

		// The public wording of the condition a value was stated under, in the language of the site (VM-93), only through the
		// public reader. The select and visible() already leave out values under a condition that is not released (E-5); a
		// value the reader does not return stays off as well, and a group left without values is no heading.
		$conditionIds = [];
		foreach ($sets as $itemSets) foreach ($itemSets as $set) foreach ($set['attributes'] as $attribute) if ($attribute['conditionid'] !== null) $conditionIds[] = (int)$attribute['conditionid'];
		$conditions = $conditionIds ? Items_Service_AttributeConditions::published(array_values(array_unique($conditionIds)), Zend_Registry::get('SiteContext')->getLanguage()) : [];
		foreach ($sets as $itemId => $itemSets) {
			foreach ($itemSets as $index => $set) {
				foreach ($set['attributes'] as $id => $attribute) {
					$condition = $attribute['conditionid'] === null ? null : ($conditions[(int)$attribute['conditionid']] ?? false);
					if ($condition === false) unset($set['attributes'][$id]);
					else $set['attributes'][$id]['condition'] = $condition === null ? null : Items_Service_AttributeConditions::publicText($condition);
				}
				if ($set['title'] !== '' && !$set['attributes']) unset($itemSets[$index]);
				else $itemSets[$index] = $set;
			}
			$sets[$itemId] = array_values($itemSets);
		}
		return self::titled($sets);
	}

	// The sets with the titles of their groups and values in the language of the site (VM-187), read once per tenant of the
	// rows; without a translation the main title stays. Only what is shown changes: visible() above decided on the main
	// titles, and lookups by title never read these sets.
	private static function titled(array $sets): array
	{
		$names = [];
		foreach ($sets as $itemSets) foreach ($itemSets as $set) {
			if (isset($set['clientid'])) $names[$set['clientid']]['groups'][] = (string)$set['title'];
			foreach ($set['attributes'] as $attribute) $names[(int)$attribute['clientid']]['keys'][] = (string)$attribute['attrkey'];
		}
		$language = Zend_Registry::get('SiteContext')->getLanguage();
		$titles = [];
		foreach ($names as $clientId => $list) $titles[$clientId] = Items_Service_AttributeTitles::titles($clientId, $language, $list['keys'] ?? [], $list['groups'] ?? []);
		foreach ($sets as &$itemSets) foreach ($itemSets as &$set) {
			if (isset($set['clientid'])) $set['title'] = Items_Service_AttributeTitles::group($titles[$set['clientid']], (string)$set['title']);
			foreach ($set['attributes'] as &$attribute) $attribute['title'] = Items_Service_AttributeTitles::attribute($titles[(int)$attribute['clientid']], $attribute['attrkey'], (string)$attribute['title']);
			unset($attribute, $set['clientid']);
		}
		unset($set, $itemSets);
		return $sets;
	}

	// The values of sets() that the feed and the structured data carry: [itemid => [['group', 'name', 'condition', 'text',
	// 'value', 'unitcode']]], each in the order of the page; 'text' is the display text the page shows.
	public static function published(array $sets, int $clientId): array
	{
		$conflicts = array_fill_keys(Items_Service_ProductChecks::contradicting((new Shops_Model_DbTable_Itematr())->getConditionPositions(array_keys($sets)), $clientId), true);
		$published = [];
		foreach ($sets as $itemId => $itemSets) {
			$published[$itemId] = [];
			foreach ($itemSets as $set) foreach ($set['attributes'] as $attribute) {
				$text = trim((string)$attribute['description']);
				if ($text === '' || isset($conflicts[(int)$attribute['id']]) || !self::reviewed($attribute)
					|| !Items_Service_AttributeVisibility::visible('feed', $attribute, ['visibility' => $set['visibility'] ?? null])) continue;
				$published[$itemId][] = ['group' => (string)$set['title'], 'name' => (string)$attribute['title'], 'condition' => $attribute['condition'], 'text' => $text,
					'value' => (string)$attribute['value'], 'datatype' => (string)$attribute['datatype'], 'unitcode' => (string)$attribute['unitcode']];
			}
		}
		return $published;
	}

	// "Fachlich geprüft" (user, VM-92): a value counts as checked unless its origin requires a check that is missing or
	// outdated (Items_Service_AttributeReview::state() 'unchecked' or 'changed'); values a person entered need no check.
	// The one place to change this reading.
	public static function reviewed(array $attribute): bool
	{
		return !in_array(Items_Service_AttributeReview::state($attribute), ['unchecked', 'changed'], true);
	}

	// A product detail of the product feed (Google Merchant Center): group, name with the condition, and the display text;
	// null when a part is longer than the feed takes.
	public static function detail(array $property): ?array
	{
		$detail = ['section' => $property['group'], 'name' => self::name($property), 'value' => $property['text']];
		foreach (self::DETAIL_LENGTHS as $part => $length) if (mb_strlen($detail[$part], 'UTF-8') > $length) return null;
		return $detail;
	}

	// A PropertyValue of schema.org: the number with its unit code when the display text states that number and the unit
	// has a certain code, else the display text; the condition as its measurement technique.
	public static function propertyValue(array $property): array
	{
		$value = ['@type' => 'PropertyValue', 'name' => $property['name'], 'value' => $property['text']];
		$code = self::UNIT_CODES[$property['unitcode']] ?? null;
		if ($property['unitcode'] !== '' && Items_Service_AttributeUnits::known($property['unitcode'])) $value['unitText'] = Items_Service_AttributeUnits::symbol($property['unitcode']);
		if ($code !== null && $property['datatype'] === 'number' && self::states($property['text'], $property['value'])) $value = array_replace($value, ['value' => 0 + $property['value'], 'unitCode' => $code]);
		if ($property['condition'] !== null) $value['measurementTechnique'] = $property['condition'];
		return $value;
	}

	// The name of a value in the feed: its title and, in brackets, the public wording of its condition, so that several
	// operating points of one attribute stay apart (as on eBay).
	public static function name(array $property): string
	{
		return $property['name'] . ($property['condition'] !== null ? ' (' . $property['condition'] . ')' : '');
	}

	// Whether display text $text states exactly the canonical finite number $value (decimal point or comma, no thousands
	// separator).
	private static function states(string $text, string $value): bool
	{
		if (!is_numeric($value) || !is_finite((float)$value) || preg_match_all('/-?\d+(?:[.,]\d+)?/', $text, $numbers) !== 1) return false;
		return (float)str_replace(',', '.', $numbers[0][0]) === (float)$value;
	}
}
