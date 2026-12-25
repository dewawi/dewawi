<?php

class Items_Model_Entity_Item
{
	private const INHERITED_FIELDS = [
		'title',
		'type',
		'catid',
		'description',
		'info',
		'taxid',
		'currency',
		'uomid',
		'manufacturerid',
		'brandid',
		'seriesid',
		'generation',
		'ctn',
		'origincountry',
		'originregion',
		'deliverytime',
		'deliverytimeoos',
		'video',
		'shopid',
		'shopcatid',
		'shopenabled',
		'shopdescription',
		'shopdescriptionshort',
		'shopdescriptionmini',
		'metatitle',
		'metadescription',
	];

	// The purchase data of an item, shown and changed only with DEEC_Permission::purchasePrices().
	public const PURCHASE_FIELDS = ['cost', 'margin'];

	private const VARIANT_FIELDS = [
		'sku',
		'gtin',
		'manufacturersku',
		'manufacturergtin',
		'cost',
		'price',
		'specialprice',
		'margin',
		'inventory',
		'minquantity',
		'orderquantity',
		'quantityreminder',
		'warehouseid',
		'width',
		'length',
		'height',
		'weight',
		'packwidth',
		'packlength',
		'packheight',
		'packweight',
	];

	public static function inheritedFields(): array
	{
		return self::INHERITED_FIELDS;
	}

	// Removes the purchase fields from an item form without the right to view them and locks them without the right to edit them.
	public static function limitPurchaseForm(DEEC_Form $form): void
	{
		foreach(self::PURCHASE_FIELDS as $field) {
			if(!DEEC_Permission::purchasePrices('view')) $form->removeElement($field);
			elseif(!DEEC_Permission::purchasePrices('edit')) $form->setElementData($field, ['attribs' => ['readonly' => 'readonly']]);
		}
	}

	// Leaves the purchase fields out of item values for users without the given purchase price right.
	public static function withoutPurchase(array $values, string $permission = 'view'): array
	{
		return DEEC_Permission::purchasePrices($permission) ? $values : array_diff_key($values, array_flip(self::PURCHASE_FIELDS));
	}

	public static function variantFields(): array
	{
		return self::VARIANT_FIELDS;
	}

	public static function isInheritedField(string $field): bool
	{
		return in_array(
			$field,
			self::INHERITED_FIELDS,
			true
		);
	}

	public static function isVariantField(string $field): bool
	{
		return in_array(
			$field,
			self::VARIANT_FIELDS,
			true
		);
	}

	// The current range leaves archived items out; a search for a term still finds them.
	public static function filterLifecycle(Zend_Db_Select $select, $value, array $filter, array $config, array $params): void
	{
		$column = $config['alias'].'.lifecycle';
		if($value === 'current') {
			if(trim((string)($params['keyword'] ?? '')) === '') $select->where($column.' <> ?', 'archived');
		} elseif(in_array($value, Items_Model_DbTable_Item::LIFECYCLES, true)) {
			$select->where($column.' = ?', $value);
		} else {
			$select->where('1 = 0');
		}
	}

	public static function aliasCondition(string $keyword, Zend_Db_Adapter_Abstract $db, array $config): string
	{
		if(mb_strlen($keyword) > 255) return '';
		$alias = $config['alias'];
		return $db->quoteInto($db->quoteIdentifier($alias) . '.id IN (SELECT a.itemid FROM itemalias AS a WHERE a.clientid = ' . $db->quoteIdentifier($alias) . '.clientid AND a.deleted = 0 AND a.value = ?)', $keyword);
	}

	public static function listConfig(): array
	{
		return [
			'tableClass' => 'Items_Model_DbTable_Item',
			'alias' => 'i',
			'tagShopId' => 0,

			// The physical stock over all warehouses of the item's own tenant; variants keep their own stock.
			'columns' => ['*', 'quantity' => new Zend_Db_Expr('(SELECT COALESCE(SUM(s.quantity), 0) FROM itemstock AS s WHERE s.itemid = i.id AND s.clientid = i.clientid AND s.deleted = 0)')],

			'pinned' => true,

			'search' => [
				'title',
				'sku',
				'manufacturersku',
				'description',
			],
			// A former or other number of the item (itemalias) finds it as well, exactly, within the item's tenant.
			'searchAlternative' => [self::class, 'aliasCondition'],

			'filters' => [
				'catid' => [
					'type' => 'category',
					'categoryType' => 'item',
				],
				'lifecycle' => [
					'type' => 'callback',
					'callback' => [self::class, 'filterLifecycle'],
				],
				'check' => [
					'type' => 'callback',
					'callback' => [Items_Service_ProductChecks::class, 'filter'],
				],
				'brandid' => [
					'type' => 'equals',
					'column' => 'brandid',
				],
				'manufacturerid' => [
					'type' => 'equals',
					'column' => 'manufacturerid',
				],
				'seriesid' => [
					'type' => 'category',
					'categoryType' => 'series',
					'column' => 'seriesid',
					'clientModule' => 'items',
				],
			],

			'orders' => [
				'title',
				'sku',
				'manufacturersku',
				'created',
				'modified',
			],

			'normalizers' => [
				'description' => [
					'type' => 'truncate',
					'length' => 43,
				],
			],
		];
	}
}
