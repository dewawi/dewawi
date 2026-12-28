<?php

// The filter and comparison settings of technical attributes for site pages (PD-02 P4, 3.4): what the templates of the
// technical groups of the given items allow, by key. The owner comes from the site context. A key whose lines differ in
// data type, quantity of the unit, allowed values or required condition between groups, or between its lines per
// operating point (PIM-132 E-6), is left out, as its values could not be compared. The label comes from a line without
// condition, else from the first line. Removed or retyped groups, removed templates and lines count as none. The caller
// still filters values through Items_Service_AttributeVisibility and compares only values of the same condition.
class Items_Service_AttributeFacets
{
	public static function definitions(array $itemIds): array
	{
		if(!Zend_Registry::isRegistered('SiteContext')) throw new RuntimeException('Site context missing');
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		if(!$itemIds) return [];
		$db = Zend_Db_Table::getDefaultAdapter();
		$rows = $db->fetchAll("SELECT l.attrkey, l.title, l.datatype, l.allowed_json, l.unitcode, l.filterable, l.comparable, l.conditionkind, l.conditionkey FROM item i "
			. "JOIN category g ON g.id = i.techgroupid AND g.clientid = i.clientid AND g.type = 'technical' AND g.deleted = 0 "
			. 'JOIN itematrtemplate t ON t.clientid = g.clientid AND t.categoryid = g.id AND t.deleted = 0 '
			. 'JOIN itematrtemplateline l ON l.clientid = t.clientid AND l.templateid = t.id AND l.deleted = 0 AND (l.filterable = 1 OR l.comparable = 1) '
			. 'WHERE i.clientid = ? AND i.deleted = 0 AND ' . $db->quoteInto('i.id IN (?)', $itemIds) . ' GROUP BY l.id ORDER BY l.ordering, l.id', [(int)Zend_Registry::get('SiteContext')->getClientId()]);
		$definitions = [];
		$conflicts = [];
		foreach($rows as $row) {
			$key = $row['attrkey'];
			$quantity = $row['unitcode'] !== null && Items_Service_AttributeUnits::known($row['unitcode']) ? Items_Service_AttributeUnits::quantity($row['unitcode']) : null;
			$definition = ['label' => (string)$row['title'], 'datatype' => $row['datatype'], 'unitcode' => $row['unitcode'], 'filterable' => (bool)$row['filterable'], 'comparable' => (bool)$row['comparable'],
				'conditionkind' => $row['conditionkind'], 'allowed' => $row['allowed_json'] === null ? null : (array)json_decode($row['allowed_json'], true)];
			if(!isset($definitions[$key])) {
				$definitions[$key] = $definition + ['quantity' => $quantity, 'general' => $row['conditionkey'] === ''];
				continue;
			}
			$known = $definitions[$key];
			if($known['datatype'] !== $definition['datatype'] || $known['quantity'] !== $quantity || $known['conditionkind'] !== $definition['conditionkind'] || $known['allowed'] !== $definition['allowed']) $conflicts[$key] = true;
			if(!$known['general'] && $row['conditionkey'] === '') $definitions[$key] = ['label' => $definition['label'], 'general' => true] + $definitions[$key];
			// Filter or compare only where every group and line allows it.
			$definitions[$key]['filterable'] = $known['filterable'] && $definition['filterable'];
			$definitions[$key]['comparable'] = $known['comparable'] && $definition['comparable'];
		}
		$result = [];
		foreach($definitions as $key => $definition) {
			unset($definition['quantity'], $definition['general']);
			if(!isset($conflicts[$key]) && ($definition['filterable'] || $definition['comparable'])) $result[$key] = $definition;
		}
		return $result;
	}
}
