<?php

class Shops_Controller_Action_Helper_Attributes extends Zend_Controller_Action_Helper_Abstract
{
	public function getAttributes($itemId)
	{
		$itemAttributesDb = new Shops_Model_DbTable_Itematr();
		$itemAttributes = $itemAttributesDb->getPositions($itemId);

		$itemAttributeSetsDb = new Shops_Model_DbTable_Itematrset();
		$itemAttributeSets = $itemAttributeSetsDb->getPositionSets($itemId);

		$sets = array();

		if (empty($itemAttributeSets)) {
			// If no item attribute sets are found, add a default empty item attribute set
			$sets[] = array(
				'title' => '',
				'attributes' => array()
			);
		} else {
			// Loop through item attribute sets
			foreach ($itemAttributeSets as $itemAttributeSet) {
				if($itemAttributeSet['title']) {
					$attributes = array();

					// The attributes of the set that the website shows (Items_Service_AttributeVisibility); a set without any is no heading.
					foreach ($itemAttributes as $itemAttribute) {
						if ($itemAttributeSet['id'] == $itemAttribute['atrsetid'] && Items_Service_AttributeVisibility::visible('website', $itemAttribute->toArray(), $itemAttributeSet)) {
							$attributes[$itemAttribute->id] = $itemAttribute->toArray();
						}
					}
					if (!$attributes) continue;

					// Add the item attribute set with its associated attributes to the sets array
					$sets[] = array(
						'title' => $itemAttributeSet['title'],
						'attributes' => $attributes
					);
				}
			}
		}

		// The public wording of the condition a value was stated under, only through the public reader. getPositions() and
		// visible() already leave out values under a condition that is not released (E-5); a value the reader does not return
		// stays off as well, and a set left without values is no heading.
		$conditionIds = [];
		foreach ($sets as $set) foreach ($set['attributes'] as $attribute) if ($attribute['conditionid'] !== null) $conditionIds[] = (int)$attribute['conditionid'];
		$conditions = $conditionIds ? Items_Service_AttributeConditions::published($conditionIds) : [];
		foreach ($sets as $index => &$set) {
			foreach ($set['attributes'] as $id => &$attribute) {
				$condition = $attribute['conditionid'] === null ? null : ($conditions[(int)$attribute['conditionid']] ?? false);
				if ($condition === false) unset($set['attributes'][$id]);
				else $attribute['condition'] = $condition === null ? null : Items_Service_AttributeConditions::publicText($condition);
			}
			unset($attribute);
			if ($set['title'] !== '' && !$set['attributes']) unset($sets[$index]);
		}
		unset($set);

		return array_values($sets);
	}
}
