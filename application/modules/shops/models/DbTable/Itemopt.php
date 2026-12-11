<?php

class Shops_Model_DbTable_Itemopt extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'itemopt';
	protected ?string $siteField = null;
	public const INQUIRY_OPTION_LIMIT = 200;

	protected function getPublicSelect(): Zend_Db_Table_Select
	{
		$accessories = $this->getAdapter()->select()->from(['i' => 'item'], ['id'])
			->joinInner(['c' => 'category'], 'c.id = i.shopcatid AND c.clientid = i.clientid AND c.shopid = i.shopid', [])
			->where('i.clientid = ?', $this->getClientId())->where('i.shopid = ?', $this->getSiteId())
			->where('i.deleted = ?', 0)->where('i.shopenabled = ?', 1)
			->where('c.deleted = ?', 0)->where('c.activated = ?', 1)->where('c.type = ?', 'shop');
		return parent::getPublicSelect()->where('(itemid IS NULL OR itemid = 0 OR itemid IN ('.$accessories.'))');
	}

	public function getInquiryOptions(int $parentId): array
	{
		return $this->fetchAll($this->getPublicSelect()->where('parentid = ?', $parentId)
			->order('ordering ASC')->order('id ASC')->limit(self::INQUIRY_OPTION_LIMIT + 1))->toArray();
	}

	public function getPositions(int $parentId, ?int $setId = null): Zend_Db_Table_Rowset_Abstract
	{
		$select = $this->getPublicSelect()
			->where('parentid = ?', $parentId)
			->order('ordering ASC');

		if ($setId !== null) {
			$select->where('optsetid = ?', $setId);
		}

		return $this->fetchAll($select);
	}
}
