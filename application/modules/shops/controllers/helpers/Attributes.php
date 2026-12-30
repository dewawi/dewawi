<?php

class Shops_Controller_Action_Helper_Attributes extends Zend_Controller_Action_Helper_Abstract
{
	// The attribute groups the product page shows (Shops_Service_ProductProperties::sets()).
	public function getAttributes($itemId)
	{
		return Shops_Service_ProductProperties::sets([(int)$itemId])[(int)$itemId] ?? [['title' => '', 'attributes' => []]];
	}
}
