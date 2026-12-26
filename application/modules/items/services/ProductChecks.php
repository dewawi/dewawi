<?php

// Data quality hints of the item list (PD-04 stages 1 and 2). Each rule is a fixed SQL condition on the stored item row, reviewed
// in code; no rule, column or value comes from configuration or input. The check filter of the list, its counts and the
// item selection of bulk changes and exports use the same conditions. A hint never changes, publishes or blocks anything:
// it disappears once the data is right. Unknown values are NULL, not 0, except for the weight of a physical item.
class Items_Service_ProductChecks extends Items_Service_ItemSelection
{
	// Rule => severity, in the order of the filter and the counts.
	public const RULES = [
		'S3' => 'high', 'R1' => 'high', 'R4' => 'high', 'T2' => 'high', 'M1' => 'high',
		'S1' => 'medium', 'S2' => 'medium', 'S4' => 'medium', 'S6' => 'medium', 'P1' => 'medium', 'P2' => 'medium', 'P3' => 'medium', 'R2' => 'medium', 'R5' => 'medium', 'T1' => 'medium', 'M4' => 'medium', 'K2' => 'medium',
		'S5' => 'low', 'P4' => 'low', 'R3' => 'low', 'T3' => 'low', 'M2' => 'low', 'M3' => 'low',
	];
	public const SEVERITIES = ['high' => 'danger', 'medium' => 'warning', 'low' => 'info'];
	// Filter value of the items with any hint.
	public const ANY = 'any';
	// Rules that compare purchase prices, shown only to users who may view them.
	private const PURCHASE_RULES = ['R2'];

	// The rules of the signed-in user, in the order of RULES.
	public static function rules(): array
	{
		return DEEC_Permission::purchasePrices('view') ? self::RULES : array_diff_key(self::RULES, array_flip(self::PURCHASE_RULES));
	}

	// The check filter of the item list and of its item selection.
	public static function filter(Zend_Db_Select $select, $value, array $filter, array $config, array $params): void
	{
		$clientId = (new self())->getClientId($config);
		if($value === self::ANY) $select->where(self::any($config['alias'], $clientId));
		elseif(is_string($value) && isset(self::rules()[$value])) $select->where(self::condition($value, $config['alias'], $clientId));
		else $select->where('1 = 0');
	}

	/**
	 * The number of items per rule among all matches of the item list filter, without the check filter itself, in one
	 * query: ['total' => matches, 'any' => items with a hint, 'rules' => [rule => items]].
	 */
	public function counts(array $filter): array
	{
		$this->requirePermission('view');
		unset($filter['check']);
		$clientId = $this->getClientId(self::config());
		$count = static fn(string $condition): Zend_Db_Expr => new Zend_Db_Expr('COUNT(DISTINCT CASE WHEN ' . $condition . ' THEN i.id END)');
		$columns = ['total' => new Zend_Db_Expr('COUNT(DISTINCT i.id)'), 'any' => $count(self::any('i', $clientId))];
		$ruleNames = array_keys(self::rules());
		foreach($ruleNames as $rule) $columns[$rule] = $count(self::condition($rule, 'i', $clientId));
		$select = (new Items_Model_DbTable_Item())->getAdapter()->select()->from(['i' => 'item'], $columns);
		$this->applyListFilter($select, $filter);
		$row = $select->getAdapter()->fetchRow($select);
		$rules = [];
		foreach($ruleNames as $rule) $rules[$rule] = (int)$row[$rule];
		return ['total' => (int)$row['total'], 'any' => (int)$row['any'], 'rules' => $rules];
	}

	// The rules each of the items of the tenant breaks, for the reasons of the list rows: [item id => [rule, ...]]. A duplicate
	// (S3) names its part: S3g for the GTIN, S3m for the manufacturer's item number; an invalid GTIN (S2) likewise S2g for the
	// item's own and S2m for the manufacturer's GTIN.
	public function flags(array $ids): array
	{
		$this->requirePermission('view');
		$ids = array_values(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0));
		if(!$ids) return [];
		$clientId = $this->getClientId(self::config());
		$rules = array_merge(array_keys(self::rules()), ['S2g', 'S2m', 'S3g', 'S3m']);
		$columns = ['id'];
		foreach($rules as $rule) $columns[$rule] = new Zend_Db_Expr('CASE WHEN ' . self::condition($rule, 'i', $clientId) . ' THEN 1 ELSE 0 END');
		$db = (new Items_Model_DbTable_Item())->getAdapter();
		$flags = [];
		foreach($db->fetchAll($db->select()->from(['i' => 'item'], $columns)->where('i.id IN (?)', $ids)->where('i.clientid = ?', $clientId)->where('i.deleted = 0')) as $row) {
			$flags[(int)$row['id']] = array_values(array_filter($rules, static fn(string $rule): bool => (int)$row[$rule] === 1));
		}
		return $flags;
	}

	private static function any(string $a, int $clientId): string
	{
		return '(' . implode(' OR ', array_map(static fn(string $rule): string => '(' . self::condition($rule, $a, $clientId) . ')', array_keys(self::rules()))) . ')';
	}

	// The condition of a rule for the item row $a of the tenant $clientId. Rules for public items follow
	// Items_Service_Publication and the website the item is assigned to; texts count without markup and white space.
	private static function condition(string $rule, string $a, int $clientId): string
	{
		$physical = "COALESCE($a.type, '') <> 'service'";
		$listed = implode(' AND ', Items_Service_Publication::where($a));
		$public = "$listed AND $a.shopid > 0";
		// A delivery item is shipped by its supplier: weight and dimensions matter once it is sold on the website.
		$shipped = "(COALESCE($a.type, '') NOT IN ('service', 'deliveryItem') OR ($a.type = 'deliveryItem' AND $public))";
		$blank = static fn(string $column): string => "REGEXP_REPLACE(COALESCE($a.$column, ''), '<[^>]*>|&nbsp;|[[:space:]]', '') = ''";
		// Duplicates among the items in use of the tenant; variants of one family may share a number.
		$duplicates = "FROM item d WHERE d.clientid = $clientId AND d.deleted = 0 AND d.lifecycle <> 'archived' AND COALESCE(d.type, '') <> 'service'";
		$families = 'HAVING COUNT(DISTINCT COALESCE(NULLIF(d.parentid, 0), d.id)) > 1';
		// Like Items_Model_Entity_Item::activeSpecialPrice(): a special price above 0 whose period covers today.
		$today = "'" . date('Y-m-d') . "'";
		$special = "COALESCE($a.specialprice, 0) > 0 AND COALESCE($a.specialpricefrom, $today) <= $today AND COALESCE($a.specialpriceuntil, $today) >= $today";
		// Images and downloads of the item as the item page lists them.
		$media = "FROM media m WHERE m.clientid = $a.clientid AND m.parentid = $a.id AND m.module = 'items' AND m.controller = 'item' AND m.deleted = 0";
		return match($rule) {
			'S1' => "$physical AND COALESCE($a.manufacturersku, '') <> '' AND COALESCE($a.manufacturerid, 0) = 0",
			'S2' => '((' . self::condition('S2g', $a, $clientId) . ') OR (' . self::condition('S2m', $a, $clientId) . '))',
			'S2g' => "$a.lifecycle <> 'archived' AND " . self::gtinInvalid("$a.gtin"),
			'S2m' => "$a.lifecycle <> 'archived' AND " . self::gtinInvalid("$a.manufacturergtin"),
			'S3' => '((' . self::condition('S3g', $a, $clientId) . ') OR (' . self::condition('S3m', $a, $clientId) . '))',
			'S3g' => "$physical AND $a.lifecycle <> 'archived' AND $a.gtin IN (SELECT d.gtin $duplicates AND COALESCE(d.gtin, '') <> '' GROUP BY d.gtin $families)",
			'S3m' => "$physical AND $a.lifecycle <> 'archived' AND ($a.manufacturerid, $a.manufacturersku) IN (SELECT d.manufacturerid, d.manufacturersku $duplicates"
				. " AND d.manufacturerid > 0 AND COALESCE(d.manufacturersku, '') <> '' GROUP BY d.manufacturerid, d.manufacturersku $families)",
			'S4' => "$a.catid = 0",
			'S5' => "$a.lifecycle = 'phasing_out' AND $a.discontinuedate IS NULL",
			'S6' => "$a.lifecycle = 'active' AND $a.discontinuedate < '" . date('Y-m-d') . "'",
			'P1' => "$shipped AND ($a.weight IS NULL OR $a.weight <= 0)",
			'P2' => "$shipped AND ($a.length IS NULL OR $a.width IS NULL OR $a.height IS NULL) AND ($a.length IS NOT NULL OR $a.width IS NOT NULL OR $a.height IS NOT NULL OR $public)",
			'P3' => "$physical AND ($a.packweight < $a.weight OR $a.packlength < $a.length OR $a.packwidth < $a.width OR $a.packheight < $a.height)",
			'P4' => "COALESCE($a.uomid, 0) = 0",
			// Without price an item is offered on request; without an inquiry form on its website nobody can ask for it.
			'R1' => "$public AND COALESCE($a.price, 0) = 0 AND NOT ($special)"
				. " AND NOT EXISTS (SELECT 1 FROM shop s WHERE s.id = $a.shopid AND s.clientid = $a.clientid AND s.deleted = 0 AND s.inquiryenabled = 1)",
			'R2' => "$a.price > 0 AND $a.cost > $a.price",
			// An ended special price no longer matters; one that ends before it begins never applies.
			'R3' => "$a.price > 0 AND $a.specialprice >= $a.price AND COALESCE($a.specialpriceuntil, $today) >= $today",
			'R5' => "$a.specialpriceuntil < $a.specialpricefrom",
			'R4' => "COALESCE($a.taxid, 0) = 0",
			'T1' => "$public AND " . $blank('shopdescription') . ' AND ' . $blank('shopdescriptionshort') . ' AND ' . $blank('description'),
			'T2' => "$listed AND ($a.shopid <= 0 OR NOT EXISTS (SELECT 1 FROM category k WHERE k.id = $a.shopcatid AND k.clientid = $a.clientid AND k.shopid = $a.shopid"
				. " AND k.type = 'shop' AND k.activated = 1 AND k.deleted = 0))",
			'T3' => "$public AND " . $blank('shopdescriptionshort'),
			'M1' => "$public AND NOT EXISTS (SELECT 1 $media AND m.type = 'image')",
			// Without its own title an image takes the item title as alternative text and a download its file name as link.
			'M2' => "EXISTS (SELECT 1 $media AND m.type = 'image' AND TRIM(COALESCE(m.title, '')) = '')",
			'M3' => "EXISTS (SELECT 1 $media AND m.type = 'download' AND TRIM(COALESCE(m.title, '')) = '')",
			'M4' => "EXISTS (SELECT 1 $media AND m.type IN ('image', 'download') GROUP BY m.type, m.url HAVING COUNT(*) > 1)",
			// The same value twice under one title and group; several values of one attribute are right. One read for all
			// items: itematr has no index on parentid.
			'K2' => "$a.id IN (SELECT t.parentid FROM itematr t WHERE t.clientid = $clientId AND t.parentid > 0 AND t.deleted = 0 GROUP BY t.parentid, t.atrsetid, t.title, t.value HAVING COUNT(*) > 1)",
		};
	}

	// A filled GTIN that Items_Service_ProductCodes::gtinValid() refuses: not 8, 12, 13 or 14 digits, or a wrong check digit.
	// The digits are weighted 1, 3, 1, … from the right, the check digit included; LOCATE() reads a digit without a cast.
	private static function gtinInvalid(string $column): string
	{
		$value = "TRIM(COALESCE($column, ''))";
		$sum = [];
		for($position = 1; $position <= 14; $position++) $sum[] = ($position % 2 ? '' : '3 * ') . "(LOCATE(SUBSTRING(REVERSE($value), $position, 1), '0123456789') - 1)";
		return "($value <> '' AND ($value NOT REGEXP '^([0-9]{8}|[0-9]{12,14})$' OR MOD(" . implode(' + ', $sum) . ', 10) <> 0))';
	}
}
