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

		return $sets;
	}
}
