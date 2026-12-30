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
		'specialpricefrom',
		'specialpriceuntil',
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

	// The special price that applies on $date (Y-m-d, today in the application's time zone by default), as stored, or null
	// for none: a value above 0 applies on the days of its period, both included; an empty date leaves that side open, and
	// rows read without the period columns keep their special price. An empty or zero value is none. An invalid value
	// (negative or not a number) is returned whatever its period, so that callers refuse it as before.
	public static function activeSpecialPrice(array $item, ?string $date = null): ?string
	{
		$price = $item['specialprice'] ?? null;
		if($price === null || $price === '' || (is_numeric($price) && (float)$price == 0)) return null;
		if(!is_numeric($price) || (float)$price < 0) return (string)$price;
		$date ??= date('Y-m-d');
		$from = (string)($item['specialpricefrom'] ?? '');
		$until = (string)($item['specialpriceuntil'] ?? '');
		return ($from === '' || $from <= $date) && ($until === '' || $until >= $date) ? (string)$price : null;
	}

	// The special price that a sale uses on $date: only a number above 0 inside its period; otherwise null, and the list
	// price applies. The one rule of every reader that prices an item (shops, feeds, eBay, documents).
	public static function effectiveSpecialPrice(array $item, ?string $date = null): ?string
	{
		$price = self::activeSpecialPrice($item, $date);
		return $price !== null && is_numeric($price) && (float)$price > 0 ? $price : null;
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

	// Items of one technical product group, or items without one, for example to assign groups in a bulk edit.
	public static function filterTechgroup(Zend_Db_Select $select, $value, array $filter, array $config, array $params): void
	{
		$column = $config['alias'].'.techgroupid';
		if($value === 'none') $select->where($column.' IS NULL');
		elseif(preg_match('/^[1-9]\d{0,9}$/D', (string)$value)) $select->where($column.' = ?', (int)$value);
		else $select->where('1 = 0');
	}

	// The items written by the entries of the product import log that a link names (Items_Service_ImportLog::linked()), for
	// example the areas of one take-over from a manufacturer document; only entries of the items' tenant count, else no item
	// is listed.
	public static function filterImportLog(Zend_Db_Select $select, $value, array $filter, array $config, array $params): void
	{
		$items = new Items_Model_DbTable_Item();
		$logs = array_keys((new Items_Service_ImportLog($items->getAdapter(), $items->getClientId()))->linked($value));
		$alias = $config['alias'];
		$select->where($logs ? $select->getAdapter()->quoteInto($alias . '.id IN (SELECT p.itemid FROM productimportitem AS p WHERE p.clientid = ' . $alias . '.clientid AND p.logid IN (?))', $logs) : '1 = 0');
	}

	// The physical stock of an item over all warehouses of its own tenant; variants keep their own stock.
	private const STOCK = '(SELECT COALESCE(SUM(s.quantity), 0) FROM itemstock AS s WHERE s.itemid = %1$s.id AND s.clientid = %1$s.clientid AND s.deleted = 0)';

	// Items with stock, for example the remaining stock of items being phased out together with the status filter, or items
	// with a minimum stock whose stock is below it, whether or not their stock is reported.
	public static function filterStock(Zend_Db_Select $select, $value, array $filter, array $config, array $params): void
	{
		$stock = sprintf(self::STOCK, $config['alias']);
		$select->where(match($value) {
			'available' => $stock . ' > 0',
			'belowminimum' => $config['alias'] . '.minquantity > 0 AND ' . $stock . ' < ' . $config['alias'] . '.minquantity',
			default => '1 = 0',
		});
	}

	// An explicit block of an item for new purchase or sales positions: only 0 blocks; not set (NULL), 1 or a missing
	// column allow. Every path that adds a position or cart line reads this rule only here.
	public static function tradeBlocked(array $item, string $direction): bool
	{
		$field = ['purchase' => 'purchaseenabled', 'sales' => 'salesenabled'][$direction] ?? null;
		if($field === null) throw new InvalidArgumentException('Unknown trade direction');
		return isset($item[$field]) && (string)$item[$field] === '0';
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

			'columns' => ['*', 'quantity' => new Zend_Db_Expr(sprintf(self::STOCK, 'i'))],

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
				'stock' => [
					'type' => 'callback',
					'callback' => [self::class, 'filterStock'],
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
				'techgroupid' => [
					'type' => 'callback',
					'callback' => [self::class, 'filterTechgroup'],
				],
				'importlog' => [
					'type' => 'callback',
					'callback' => [self::class, 'filterImportLog'],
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
