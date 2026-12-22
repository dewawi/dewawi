<?php

class Admin_Model_DbTable_Brand extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'brand';

	// A brand still assigned to an item stays, so that no item shows a removed brand.
	public function canDelete(array $row): bool
	{
		return !(new Items_Model_DbTable_Item())->isAssigned('brandid', (int)$row['id'], (int)$row['clientid']);
	}

	public function getDeleteBlockReason(array $row): ?string
	{
		return 'ADMIN_BRAND_IN_USE';
	}
}
