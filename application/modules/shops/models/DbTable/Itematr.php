<?php

class Shops_Model_DbTable_Itematr extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'itematr';
	protected ?string $siteField = null;
	public const INQUIRY_SCAN_LIMIT = 5000;

	// Titles of attributes that only the technical selection reads, in the trimmed lower case form both PHP and SQL compare.
	public static function internalTitles(): array
	{
		return Items_Service_AttributeVisibility::internalTitles();
	}

	// Only values whose reference condition is released, with that release for Items_Service_AttributeVisibility::visible()
	// (E-5): every public reader of the website goes through this select.
	protected function getPublicSelect(): Zend_Db_Table_Select
	{
		return parent::getPublicSelect()->from($this->_name, ['*', Items_Service_AttributeVisibility::CONDITION_FIELD => new Zend_Db_Expr(Items_Service_AttributeVisibility::conditionPublic($this->_name))])
			->where(Items_Service_AttributeVisibility::conditionWhere($this->_name));
	}

	// The rows of the given fields (title => key or null, Items_Service_AttributeIdentity::field()): by key, else by title.
	public function getInquiryAttributes(array $itemIds, array $fields): array
	{
		if(!$itemIds || !$fields) return [];
		// With the levels of attribute and group, so that a filter over a value the inquiry may not show filters nothing, and
		// the key of the released reference condition (getPublicSelect() reads no other) for a filter that names one.
		$select = $this->getPublicSelect()->reset(Zend_Db_Select::COLUMNS)->columns(['id', 'parentid', 'atrsetid', 'attrkey', 'title', 'value', 'description' => new Zend_Db_Expr('LEFT(description, 1001)'), 'uom', 'visibility',
			'groupvisibility' => new Zend_Db_Expr('(SELECT s.visibility FROM itematrset s WHERE s.id = itematr.atrsetid AND s.parentid = itematr.parentid AND s.clientid = itematr.clientid AND s.deleted = 0)'),
			'conditionkey' => new Zend_Db_Expr('(SELECT c.conditionkey FROM itematrcondition c WHERE c.id = itematr.conditionid AND c.clientid = itematr.clientid)')], $this->_name)
			->where('parentid IN (?)', $itemIds)->where(Items_Service_AttributeIdentity::fieldWhere($fields, $this->_name))
			->where('(atrsetid = 0 OR EXISTS (SELECT 1 FROM itematrset s WHERE s.id = itematr.atrsetid AND s.parentid = itematr.parentid AND s.clientid = itematr.clientid AND s.deleted = 0))')
			->order('parentid ASC')->order('id ASC')->limit(self::INQUIRY_SCAN_LIMIT + 1);
		return $this->fetchAll($select)->toArray();
	}

	// The public values of the given items for Shops_Service_ProductProperties, by item and ordering.
	public function getItemsPositions(array $itemIds): array
	{
		return $itemIds ? $this->fetchAll($this->getPublicSelect()->where('parentid IN (?)', $itemIds)->order(['parentid ASC', 'ordering ASC', 'id ASC']))->toArray() : [];
	}

	// The active values at reference conditions of the given items, released or not, for the contradiction rule
	// (Items_Service_ProductChecks::contradicting()): a public value that contradicts a hidden one stays off as well.
	public function getConditionPositions(array $itemIds): array
	{
		return $itemIds ? $this->fetchAll(parent::getPublicSelect()->from($this->_name, ['id', 'parentid', 'attrkey', 'instancekey', 'conditionid', 'value', 'unitcode'])
			->where('parentid IN (?)', $itemIds)->where('attrkey IS NOT NULL')->where('conditionid IS NOT NULL'))->toArray() : [];
	}

	public function getPositions(int $parentId, ?int $setId = null): Zend_Db_Table_Rowset_Abstract
	{
		$select = $this->getPublicSelect()
			->where('parentid = ?', $parentId)
			->order('ordering ASC');

		if ($setId !== null) {
			$select->where('atrsetid = ?', $setId);
		}

		return $this->fetchAll($select);
	}

	// The attributes of item $itemId in group $setId for a shop quote (Items_Service_DocumentAttributes::groups()), with
	// the release of their reference condition: unlike getPositions() also the values at conditions that are not
	// released, so that visible() hides them and a group they alone fill is left out like one whose values are all hidden.
	public function getDocumentPositions(int $itemId, int $setId): array
	{
		$select = parent::getPublicSelect()->from($this->_name, ['*', Items_Service_AttributeVisibility::CONDITION_FIELD => new Zend_Db_Expr(Items_Service_AttributeVisibility::conditionPublic($this->_name))])
			->where('parentid = ?', $itemId)->where('atrsetid = ?', $setId)->order('ordering ASC');
		return $this->fetchAll($select)->toArray();
	}

	public function getPositionsBySku(string $sku, ?int $setId = null): Zend_Db_Table_Rowset_Abstract
	{
		$select = $this->getPublicSelect()
			->where('sku = ?', $sku)
			->order('ordering ASC');

		if ($setId !== null) {
			$select->where('atrsetid = ?', $setId);
		}

		return $this->fetchAll($select);
	}

	public function getPositionsByTitle(string $title, ?int $setId = null): Zend_Db_Table_Rowset_Abstract
	{
		$select = $this->getPublicSelect()
			->where('title = ?', $title)
			->order('ordering ASC');

		if ($setId !== null) {
			$select->where('atrsetid = ?', $setId);
		}

		return $this->fetchAll($select);
	}

	public function getPositionsBySkuAndTitle(string $sku, string $title, ?int $setId = null): Zend_Db_Table_Rowset_Abstract
	{
		$select = $this->getPublicSelect()
			->where('sku = ?', $sku)
			->where('title = ?', $title)
			->order('ordering ASC');

		if ($setId !== null) {
			$select->where('atrsetid = ?', $setId);
		}

		return $this->fetchAll($select);
	}
}
