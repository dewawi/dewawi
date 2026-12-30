<?php

// The item attributes a customer document prints (PD-02 P1, PIM-132 E-5): the levels of attribute and group decide
// (Items_Service_AttributeVisibility, channel documents), and a value at a reference condition is printed only while
// that revision of the condition is released, with its public wording. Issued documents keep their archived original;
// only what is rendered anew reads this: documents that are not issued, the item data sheet, the shop quote and the
// marked reconstruction. The wording is that of the document's language where the condition is translated (VM-93), and so
// are the titles of attributes and groups (VM-187).
class Items_Service_DocumentAttributes
{
	// The attribute groups of item $itemId read through $setsDb and $attributesDb (the tenant's item models, or the site's
	// for a shop quote), as [title, description, attributes]; each attribute carries 'condition', the public wording of its
	// released reference condition or null without one. A group whose attributes are all hidden is left out, and a group
	// without attributes prints its title and description only at a level documents show (PIM-132 VM-126); values without
	// group follow under 'Sonstiges'. $language: the document's language; null or the main language prints the main wording
	// and titles.
	public static function groups(int $itemId, $setsDb, $attributesDb, ?string $language = null): array
	{
		$groups = [];
		foreach($setsDb->getPositionSets($itemId) as $set) {
			$attributes = $attributesDb->getDocumentPositions($itemId, (int)$set['id']);
			$shown = Items_Service_AttributeVisibility::filter('documents', $attributes, ['visibility' => $set['visibility'] ?? null]);
			if($attributes ? $shown : Items_Service_AttributeVisibility::visible('documents', [], ['visibility' => $set['visibility'] ?? null])) $groups[] = ['title' => $set['title'], 'description' => $set['description'], 'attributes' => $shown, 'clientid' => (int)$set['clientid']];
		}
		$other = Items_Service_AttributeVisibility::filter('documents', $attributesDb->getDocumentPositions($itemId, 0));
		if($other) $groups[] = ['title' => 'Sonstiges', 'description' => '', 'attributes' => $other, 'clientid' => 0];
		return self::titled(self::worded($groups, $language), $language);
	}

	// Per item of $itemIds of the signed-in user's tenant, the printable values (with a text) that customer documents leave
	// out only because their reference condition is not released: itemid => [count, condition ids], for the hint at the
	// positions of a document that is not issued.
	public static function withheld(array $itemIds): array
	{
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		if(!$itemIds) return [];
		$attributesDb = new Items_Model_DbTable_Itematr();
		$db = $attributesDb->getAdapter();
		$rows = $db->fetchAll('SELECT a.parentid, a.title, a.attrkey, a.visibility, a.conditionid, ' . Items_Service_AttributeVisibility::conditionPublic('a') . ' AS ' . Items_Service_AttributeVisibility::CONDITION_FIELD
			. ', s.visibility AS groupvisibility FROM itematr a LEFT JOIN itematrset s ON s.id = a.atrsetid AND s.parentid = a.parentid AND s.clientid = a.clientid AND s.deleted = 0'
			. ' WHERE a.clientid = ? AND a.deleted = 0 AND a.conditionid IS NOT NULL AND TRIM(COALESCE(a.description, \'\')) <> \'\' AND (a.atrsetid = 0 OR s.id IS NOT NULL) AND ' . $db->quoteInto('a.parentid IN (?)', $itemIds),
			[$attributesDb->getClientId()]);
		$result = [];
		foreach($rows as $row) {
			$group = $row['groupvisibility'] === null ? null : ['visibility' => $row['groupvisibility']];
			if(Items_Service_AttributeVisibility::decision('documents', $row, $group)['source'] !== 'condition') continue;
			$item = (int)$row['parentid'];
			$result[$item]['count'] = ($result[$item]['count'] ?? 0) + 1;
			$result[$item]['conditions'][(int)$row['conditionid']] = true;
		}
		foreach($result as &$entry) $entry['conditions'] = array_keys($entry['conditions']);
		return $result;
	}

	// The groups with the public wording of each value's released condition, read for the tenant of the value; a value
	// whose condition is no longer released by then is left out, and so is a group left without values.
	private static function worded(array $groups, ?string $language): array
	{
		$ids = [];
		foreach($groups as $group) foreach($group['attributes'] as $attribute) if($attribute['conditionid'] !== null) $ids[(int)$attribute['clientid']][] = (int)$attribute['conditionid'];
		$released = [];
		foreach($ids as $clientId => $conditionIds) $released[$clientId] = Items_Service_AttributeConditions::released($clientId, $conditionIds, $language);
		foreach($groups as $index => &$group) {
			if(!$group['attributes']) continue;
			foreach($group['attributes'] as $id => &$attribute) {
				$condition = $attribute['conditionid'] === null ? null : ($released[(int)$attribute['clientid']][(int)$attribute['conditionid']] ?? false);
				if($condition === false) unset($group['attributes'][$id]);
				else $attribute['condition'] = $condition === null ? null : Items_Service_AttributeConditions::publicText($condition);
			}
			unset($attribute);
			if(!$group['attributes']) unset($groups[$index]);
			else $group['attributes'] = array_values($group['attributes']);
		}
		unset($group);
		return array_values($groups);
	}

	// The groups with the titles of their groups and attributes in $language, read for the tenant of each (VM-187); the
	// group 'Sonstiges' keeps its title.
	private static function titled(array $groups, ?string $language): array
	{
		$names = [];
		foreach($groups as $group) {
			if($group['clientid']) $names[$group['clientid']]['groups'][] = (string)$group['title'];
			foreach($group['attributes'] as $attribute) $names[(int)$attribute['clientid']]['keys'][] = (string)$attribute['attrkey'];
		}
		$titles = [];
		foreach($names as $clientId => $list) $titles[$clientId] = Items_Service_AttributeTitles::titles($clientId, $language, $list['keys'] ?? [], $list['groups'] ?? []);
		foreach($groups as &$group) {
			if($group['clientid']) $group['title'] = Items_Service_AttributeTitles::group($titles[$group['clientid']], (string)$group['title']);
			foreach($group['attributes'] as &$attribute) $attribute['title'] = Items_Service_AttributeTitles::attribute($titles[(int)$attribute['clientid']], $attribute['attrkey'], (string)$attribute['title']);
			unset($attribute, $group['clientid']);
		}
		unset($group);
		return $groups;
	}
}
