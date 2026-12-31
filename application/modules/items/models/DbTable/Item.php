<?php

class Items_Model_DbTable_Item extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'item';

	// Import columns besides the item table columns: the ID as a check, references by name, price discount and eBay listing data.
	const IMPORT_ALIASES = ['id', 'manufacturer', 'tax', 'uom', 'brand', 'series', 'category', 'shopcategory', 'technicalgroup', 'dewawidiscount', 'ebayuserid', 'ebaycategory1', 'ebaycategory2', 'ebaystorecategory1', 'ebaystorecategory2', 'variantof', 'slug', 'shippingclass', 'producer'];
	// Columns of the product data export that the import reads without any effect: the website address and the shipping
	// class are maintained on the website.
	const IMPORT_IGNORED = ['slug', 'shippingclass', 'producer'];

	// The eBay listing columns, written to the listing by their own rules; ebaytitle and the other eBay item columns are item fields.
	const EBAY_LISTING = ['ebayuserid', 'ebaycategory1', 'ebaycategory2', 'ebaystorecategory1', 'ebaystorecategory2'];

	// Item columns an import never writes (the production partner is internal and stays out of every profile), references checked within the tenant (field => [table, column]), name aliases
	// resolved to such a reference (alias => [field, column]), category path aliases and the item types.
	const IMPORT_EXCLUDED = ['id', 'clientid', 'parentid', 'created', 'createdby', 'modified', 'modifiedby', 'locked', 'lockedtime', 'deleted', 'producerid', 'techgroupid'];

	const IMPORT_REFERENCES = ['catid' => ['category', 'id'], 'shopcatid' => ['category', 'id'], 'shopid' => ['shop', 'id'], 'taxid' => ['taxrate', 'id'], 'uomid' => ['uom', 'id'], 'manufacturerid' => ['manufacturer', 'id'], 'brandid' => ['brand', 'id'], 'seriesid' => ['category', 'id'], 'warehouseid' => ['warehouse', 'id'], 'deliverytime' => ['deliverytime', 'title'], 'deliverytimeoos' => ['deliverytime', 'title']];

	const IMPORT_NAME_REFERENCES = ['manufacturer' => ['manufacturerid', 'name'], 'tax' => ['taxid', 'rate'], 'uom' => ['uomid', 'title'], 'brand' => ['brandid', 'name'], 'series' => ['seriesid', 'title']];

	// The technical product group (PD-02 P4) is set only by its path among the live technical groups of the tenant, never by
	// its ID (techgroupid is excluded).
	const IMPORT_CATEGORY_PATHS = ['category' => 'catid', 'shopcategory' => 'shopcatid', 'technicalgroup' => 'techgroupid'];
	const IMPORT_CATEGORY_TYPES = ['catid' => 'item', 'shopcatid' => 'shop', 'techgroupid' => 'technical'];

	const TYPES = ['stockItem', 'deliveryItem', 'service'];

	// Product status codes in their usual order; the status never changes on its own and no variant or category inherits it.
	const LIFECYCLES = ['in_development', 'active', 'phasing_out', 'discontinued', 'archived'];

	const LIFECYCLE_SOURCES = ['ui', 'import', 'bulk'];
	// The import lists of the media types, as the modes of the preview name them.
	private const MEDIA_LISTS = ['image' => 'images', 'download' => 'downloads'];

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function insert(array $data)
	{
		return parent::insert($data + ['shopid' => 0]);
	}

	protected function prepareUpdateData(array $data): array
	{
		// Variant parents are assigned by the variant service when the item is created.
		unset($data['parentid']);
		return parent::prepareUpdateData($data);
	}

	public static function lifecycles(): array
	{
		return array_combine(self::LIFECYCLES, array_map(static fn($code) => 'ITEMS_LIFECYCLE_'.strtoupper($code), self::LIFECYCLES));
	}

	// Badge variant of a status other than active, as lists and pickers show it; null for active or unknown codes.
	public static function lifecycleVariant(string $lifecycle): ?string
	{
		if($lifecycle === 'active' || !in_array($lifecycle, self::LIFECYCLES, true)) return null;
		return in_array($lifecycle, ['discontinued', 'archived'], true) ? 'default' : 'warning';
	}

	// Records status changes [itemid, previous, lifecycle] of the tenant inside the caller's transaction.
	public function logLifecycle(array $changes, string $source): void
	{
		if(!in_array($source, self::LIFECYCLE_SOURCES, true)) throw new InvalidArgumentException('Invalid lifecycle source');
		$adapter = $this->getAdapter();
		foreach($changes as [$itemId, $previous, $lifecycle]) {
			if($previous === $lifecycle) continue;
			$adapter->insert('itemlifecyclelog', ['clientid' => $this->getClientId(), 'itemid' => (int)$itemId, 'previous' => (string)$previous, 'lifecycle' => (string)$lifecycle,
				'source' => $source, 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->getUserId()]);
		}
	}

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function importCsv($stream, string $separator = ',', string $enclosure = '"', ?Items_Service_ImportValidation $validation = null, bool $existing = false): array
	{
		$validation = $validation ?? new Items_Service_ImportValidation();
		$rows = Items_Service_CsvImport::read($stream, $separator, $enclosure, ['sku'], $validation);
		return Items_Service_CsvImport::transaction($this->getAdapter(), $this->getClientId(), $this->importTables($rows), function() use ($rows, $validation, $existing) {
			$identities = [];
			// The CSV contract before the preview: delivered lists replace the stored ones and empty cells clear.
			$modes = ['images' => 'replace', 'downloads' => 'replace'];
			return $this->saveImport($this->prepareImport($rows, [], $validation, null, $existing, $modes), $rows, $identities, $modes);
		});
	}

	public function importTables(array $rows): array
	{
		$columns = self::importColumns($rows);
		$tables = ['item'];
		if(preg_grep('/^(?:image|media)\d*url$/D', $columns)) $tables[] = 'media';
		if(preg_grep('/^media\d*language$/D', $columns)) $tables[] = 'language';
		if(array_intersect(['shopid', 'shopcatid', 'shopcategory'], $columns)) $tables = array_merge($tables, ['slug', 'slugredirect']);
		if(in_array('ebayuserid', $columns, true)) $tables[] = 'ebaylisting';
		if(in_array('lifecycle', $columns, true)) $tables[] = 'itemlifecyclelog';
		return $tables;
	}

	// Columns of the first structurally valid row; an import area may also be empty.
	protected static function importColumns(array $rows): array
	{
		foreach($rows as $row) if(empty($row['_invalid'])) return array_keys($row);
		return [];
	}

	// Each existing item gets a change plan so that the preview can show it and unchanged items are not written.
	// With $existing rows of unknown SKUs are errors instead of new items. An id column only confirms the item of the SKU.
	// $clear null is the CSV contract of importCsv(); an array is the workbook contract, where an empty cell keeps the stored
	// value of an existing item unless its field is listed in $clear, and a new item gets its defaults.
	// Without $resolvePlaceholders (a DEWAWI export file) #placeholders# are text and stay as they are.
	public function prepareImport(array $rows, array $attributeValues = [], ?Items_Service_ImportValidation $validation = null, ?array $clear = null, bool $existing = false, array $modes = [], bool $resolvePlaceholders = true): array
	{
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$validation = $validation ?? new Items_Service_ImportValidation();
		$validation->setRows($rows);
		$items = Items_Service_CsvImport::items($adapter, $clientId, array_column($rows, 'sku'), $validation);
		$skuKeys = Items_Service_CsvImport::skuKeys($adapter, array_column($rows, 'sku'));
		$columns = Items_Service_CsvImport::columns($adapter, 'item');
		$mediaColumns = Items_Service_CsvImport::columns($adapter, 'media');
		$allowed = array_diff_key($columns, array_flip(self::IMPORT_EXCLUDED));
		$attributeRows = null;
		$references = [];
		$load = function(string $table) use (&$references, $adapter, $clientId): array {
			if(!isset($references[$table])) $references[$table] = Items_Service_CsvImport::references($adapter, $clientId, $table);
			return $references[$table];
		};
		$prepared = [];
		$purchaseEdit = $parents = null;
		$validation->duplicateSkus($rows, $skuKeys, $items);
		foreach($rows as $row) {
			$validation->resources();
			if(!empty($row['_invalid'])) { $validation->checked($row); continue; }
			$line = $row['_line'];
			$validation->required($row, 'sku');
			$sku = $row['sku'];
			$validation->fields(['sku' => $sku], $columns, $row);
			$hasShopContext = !$validation->failed($row, 'sku') || array_key_exists('shopid', $row);
			$item = $items[$sku] ?? null;
			// The ID never selects the item to write; a foreign, deleted or other item's ID is an error.
			if(trim((string)($row['id'] ?? '')) !== '' && !$validation->failed($row, 'sku')) {
				if(!preg_match('/^\d+$/D', trim((string)$row['id']))) $validation->add($row, 'id', 'integer');
				elseif(!$item || (int)$item['id'] !== (int)$row['id']) $validation->add($row, 'id', 'id_mismatch');
			}
			// The parent of a variant is only compared, never written: a differing, unknown or new one is a notice, and an
			// empty cell says nothing. Variants are created, moved and cut loose on the item page only.
			$parent = trim((string)($row['variantof'] ?? ''));
			if($parent !== '' && !$validation->failed($row, 'sku')) {
				$parents ??= array_column($adapter->fetchAll('SELECT id, sku FROM item WHERE clientid = ? AND deleted = 0 AND id IN ('.implode(', ', array_unique(array_merge([0], array_map('intval', array_column($items, 'parentid'))))).')', [$clientId]), 'sku', 'id');
				$stored = $item ? (string)($parents[(int)$item['parentid']] ?? '') : '';
				if(!$item || mb_strtolower($stored) !== mb_strtolower($parent)) $validation->notice($row, 'variantof', $item ? 'variant_parent' : 'variant_parent_new', ['stored' => $stored, 'file' => $parent]);
			}
			// A doubtful GTIN, country of origin or customs tariff number only informs, as on the item page: imported as given.
			foreach(Items_Service_ProductCodes::hints($row) as $field => $hint) $validation->notice($row, $field, 'code_hint', ['hint' => $hint, 'value' => trim((string)$row[$field])]);
			// A new item needs the choice to create items and, in a workbook, a title column.
			$missing = !$item && !$validation->failed($row, 'sku') && ($existing || ($clear !== null && !array_key_exists('title', $row)));
			if($missing) $validation->add($row, 'sku', 'item_missing');
			if($resolvePlaceholders) {
				if(array_key_exists($sku, $attributeValues)) $placeholders = $attributeValues[$sku];
				else {
					$attributeRows ??= Items_Service_CsvImport::positions($adapter, $clientId, 'itematr', array_column($items, 'id'));
					$placeholders = $item ? array_column($attributeRows[(int)$item['id']] ?? [], 'description', 'title') : [];
				}
				$placeholders = array_replace($placeholders, array_diff_key($row, ['_line' => true]));
				$row = Items_Service_CsvImport::placeholders($row, $placeholders);
				$validation->placeholders($row);
			}
			$row['sku'] = $item ? $item['sku'] : $sku;
			$kept = $empty = [];
			if($clear !== null) {
				// Media and eBay listing columns follow their own rules; the SKU and the ID and parent checks are never empty values.
				foreach($row as $column => $value) {
					if(!is_string($value) || trim($value) !== '' || in_array($column, ['sku', 'id', 'variantof', ...self::IMPORT_IGNORED, ...Items_Service_ProductProfiles::LIST_PRICES, ...Items_Service_PriceList::OPEN_COLUMNS], true) || str_starts_with($column, '_') || in_array($column, self::EBAY_LISTING, true) || self::mediaColumn($column)) continue;
					$field = self::importField($column);
					// The preview names the file column of each empty field.
					if($item) $empty[$field] = $column;
					if($item && in_array($field, $clear, true)) {
						// A chosen reference is cleared by its ID column as well as by its name or path.
						if($column === $field && isset(self::IMPORT_REFERENCES[$field])) $row[$column] = '0';
						continue;
					}
					// A new item writes empty text cells as the CSV import does; the price, cost and tax rate get their defaults,
					// number cells those of their columns below.
					if(!$item && !in_array($field, ['price', 'cost', 'taxid'], true)) continue;
					unset($row[$column]);
					if($item && ($item[$field] ?? null) !== null && $item[$field] !== '') $kept[$field] = $item[$field];
				}
				if(!$item && !$missing && trim((string)($row['title'] ?? '')) === '') $validation->add($row, 'title', 'required');
			}
			// An empty number cell of a new item takes the default of its column, in a CSV file as in a workbook; a stored
			// item keeps the rules above.
			if(!$item) foreach($row as $column => $value) if(is_string($value) && trim($value) === '' && preg_match('/^(?:tinyint|int)\b/', $columns[$column]['COLUMN_TYPE'] ?? '')) unset($row[$column]);
			$shopId = (int)($item['shopid'] ?? 0);
			if(array_key_exists('shopid', $row)) {
				$shopValues = $validation->fields(['shopid' => $row['shopid']], $columns, $row);
				$shopId = $shopValues['shopid'] ?? null;
				if($shopId === 0) unset($row['shopcategory'], $row['shopcatid']);
			}
			if($shopId !== null && $shopId !== 0 && (array_key_exists('shopid', $row) || array_key_exists('shopcategory', $row) || array_key_exists('shopcatid', $row))) {
				$shops = array_column($load('shop'), null, 'id');
				if(!isset($shops[$shopId])) $validation->add($row + ['shopid' => $shopId], 'shopid', 'reference_invalid');
			}
			foreach(self::IMPORT_NAME_REFERENCES as $alias => [$field, $label]) {
				if(!array_key_exists($alias, $row)) continue;
				$table = self::IMPORT_REFERENCES[$field][0];
				// A series is found by its name only among the active series; a brand never follows the manufacturer.
				$references = $alias === 'series' ? array_filter($load($table), static fn(array $category): bool => $category['type'] === 'series' && (int)$category['activated'] === 1) : $load($table);
				// A name may stand beside its ID column, as the export writes both where a name is not unique (VM-66).
				$id = array_key_exists($field, $row) ? Items_Service_CsvImport::idCell((string)$row[$field]) : null;
				$resolved = $validation->capture($row, $alias, fn() => Items_Service_CsvImport::named($references, $load($table), $label, $row[$alias], $id, $line, $alias));
				if($resolved !== null) $row[$field] = $resolved;
			}
			$group = null;
			foreach(self::IMPORT_CATEGORY_PATHS as $alias => $field) {
				if(!array_key_exists($alias, $row)) continue;
				$id = array_key_exists($field, $row) ? Items_Service_CsvImport::idCell((string)$row[$field]) : null;
				if($id !== null && $field === 'techgroupid') { $validation->add($row, $field, 'duplicate_reference'); continue; }
				if($field === 'shopcatid' && (!$hasShopContext || $validation->failed($row, 'shopid'))) continue;
				// A path beside its filled ID column (VM-66): the ID decides when the path is its own; as for names, ID 0 or
				// another category of the tenant conflicts.
				if($id !== null && $id !== '' && $row[$alias] !== '') {
					$categories = array_column($load('category'), null, 'id');
					if($id === '0' || (isset($categories[$id]) && $this->importCategoryPath($categories, (int)$id, self::IMPORT_CATEGORY_TYPES[$field], (int)$shopId) !== $row[$alias])) $validation->add($row, $alias, 'reference_conflict', ['id' => $id]);
					continue;
				}
				if($id !== null && $row[$alias] === '') continue;
				$resolved = $validation->capture($row, $alias, fn() => $this->importCategory($load('category'), $row[$alias], self::IMPORT_CATEGORY_TYPES[$field], (int)$shopId, $line));
				if($resolved !== null && $field === 'techgroupid') $group = $resolved;
				elseif($resolved !== null) $row[$field] = $resolved;
			}
			foreach(['deliverytime', 'deliverytimeoos'] as $field) {
				if(!isset($row[$field]) || $row[$field] === '') continue;
				$times = $load('deliverytime');
				if(!ctype_digit((string)$row[$field]) || in_array($row[$field], array_column($times, 'title'), true)) {
					$resolved = $validation->capture($row, $field, fn() => $this->importReference($times, 'title', $row[$field], $line, $field));
					if($resolved !== null) $row[$field] = $resolved; else unset($row[$field]);
				}
			}
			$data = $validation->fields(array_diff_key(array_intersect_key($row, $allowed), array_filter(['shopid' => $validation->failed($row, 'shopid'), 'sku' => $validation->failed($row, 'sku')])), $columns, $row);
			$data = $validation->capture($row, 'dewawidiscount', fn() => Items_Service_CsvImport::discount($data, $row['dewawidiscount'] ?? '', $line, !$validation->failed($row, 'price'))) ?? $data;
			foreach(self::IMPORT_REFERENCES as $field => [$table]) {
				if($field === 'shopid' || !isset($data[$field]) || $data[$field] === 0 || ($field === 'shopcatid' && (!$hasShopContext || $validation->failed($row, 'shopid')))) continue;
				$matches = array_column($load($table), null, 'id');
				$reference = $matches[$data[$field]] ?? null;
				if(!$reference || ($field === 'catid' && $reference['type'] !== 'item') || ($field === 'seriesid' && $reference['type'] !== 'series') || ($field === 'shopcatid' && ($reference['type'] !== 'shop' || (int)$reference['shopid'] !== (int)($data['shopid'] ?? $item['shopid'] ?? 0)))) $validation->add($row, $field, 'reference_invalid', [], 'CSV row '.$line.': invalid reference '.$field);
			}
			// Purchase data change only with the right to edit them; a file exported before keeps them as they are.
			foreach(Items_Model_Entity_Item::PURCHASE_FIELDS as $field) {
				if(!array_key_exists($field, $data) || $validation->failed($row, $field)) continue;
				$none = $data[$field] === null || $data[$field] === '';
				$same = $item ? ($none ? ($item[$field] ?? '') === '' : is_numeric($item[$field] ?? null) && (float)$data[$field] == (float)$item[$field]) : $none;
				if(!$same && !($purchaseEdit ??= DEEC_Permission::purchasePrices('edit'))) $validation->add($row, $field, 'purchase_price', [], 'CSV row '.$line.': purchase price without permission');
			}
			if(isset($data['currency'])) $data['currency'] = $validation->capture($row, 'currency', fn() => Items_Service_CsvImport::currency($data['currency'], $load('currency'), $line));
			if(isset($data['type']) && $data['type'] !== '' && !in_array($data['type'], self::TYPES, true)) $validation->add($row, 'type', 'item_type', [], 'CSV row '.$line.': invalid item type');
			// An empty status cell gives a new item the default status; an existing item keeps no empty status.
			if(!$item && ($data['lifecycle'] ?? null) === '') unset($data['lifecycle']);
			if(array_key_exists('lifecycle', $data) && !in_array($data['lifecycle'], self::LIFECYCLES, true)) $validation->add($row, 'lifecycle', 'lifecycle_invalid', [], 'CSV row '.$line.': invalid lifecycle');
			foreach(['brandid', 'seriesid'] as $field) if(array_key_exists($field, $data) && !$data[$field]) $data[$field] = null;
			// An empty path (a new item, or a cleared column) is no group.
			if($group !== null) $data['techgroupid'] = $group ?: null;
			foreach(['discontinuedate', 'specialpricefrom', 'specialpriceuntil'] as $field) {
				if(($data[$field] ?? null) === '') $data[$field] = null;
				if(isset($data[$field]) && (!($date = DateTime::createFromFormat('!Y-m-d', $data[$field])) || $date->format('Y-m-d') !== $data[$field])) $validation->add($row, $field, 'date', [], 'CSV row '.$line.': invalid date');
			}
			// The special price period of the file or, where a column is missing, the stored one must not end before it begins.
			$from = array_key_exists('specialpricefrom', $data) ? $data['specialpricefrom'] : ($item['specialpricefrom'] ?? null);
			$until = array_key_exists('specialpriceuntil', $data) ? $data['specialpriceuntil'] : ($item['specialpriceuntil'] ?? null);
			if($from !== null && $until !== null && !$validation->failed($row, 'specialpricefrom') && !$validation->failed($row, 'specialpriceuntil') && $until < $from) $validation->add($row, array_key_exists('specialpriceuntil', $data) ? 'specialpriceuntil' : 'specialpricefrom', 'special_price_period', [], 'CSV row '.$line.': special price period ends before it begins');
			if(!$item && !$validation->failed($row, 'sku')) {
				$data += ['catid' => 0, 'shopid' => 0, 'currency' => 'EUR', 'inventory' => 1];
				if(!array_key_exists('taxid', $data)) {
					$taxrates = $load('taxrate');
					usort($taxrates, static fn($a, $b) => $a['ordering'] <=> $b['ordering']);
					if(!$taxrates) $validation->add($row, 'taxid', 'reference_missing', [], 'CSV row '.$line.': no default tax rate');
					else $data['taxid'] = (int)$taxrates[0]['id'];
				}
			}
			if(!$validation->failed($row, 'shopid') && !$validation->failed($row, 'shopcatid') && !$validation->failed($row, 'shopcategory') && !$validation->failed($row, 'shopenabled') && !$validation->failed($row, 'sku')) {
				$data = $validation->capture($row, 'shopid', fn() => (new Items_Service_ShopAssignment($clientId, $adapter))->normalize($data, $item ?: [])) ?? $data;
			}
			$media = $this->importMedia($row, $mediaColumns, $clientId, $line, $validation, $clear);
			$listing = null;
			if(array_key_exists('ebayuserid', $row) && $row['ebayuserid'] !== '') {
				$listing = [];
				if($row['ebayuserid'] !== '0') $listing['accountid'] = $validation->capture($row, 'ebayuserid', fn() => $this->importReference($load('ebayaccount'), 'userid', $row['ebayuserid'], $line, 'ebayuserid'));
				foreach(['ebaycategory1' => 'category1', 'ebaycategory2' => 'category2', 'ebaystorecategory1' => 'ebaystorecategory1', 'ebaystorecategory2' => 'ebaystorecategory2'] as $source => $target) if(isset($row[$source])) $listing[$target] = $row[$source];
				$listing = $validation->fields($listing, Items_Service_CsvImport::columns($adapter, 'ebaylisting'), $row);
			}
			$plan = $item ? $this->importChanges($item, $data, $columns, $media, $listing, $row, $modes) : null;
			// A validity that ends before it begins with the stored date of the other column.
			foreach($plan['invalid'] ?? [] as $column) $validation->add($row, $column, 'media_validity');
			// Empty title cells of listed files keep the stored titles; the preview offers to clear them by their column.
			if($plan) $plan += ['kept' => $kept + $plan['titles'], 'empty' => $empty + array_combine(array_keys($plan['titles']), array_keys($plan['titles'])), 'line' => $line];
			$prepared[] = [$item, $data, $media, $listing, $plan];
			$validation->checked($row);
		}

		$validation->finish();
		return $prepared;
	}

	public function saveImport(array $prepared, array $rows, array &$identities = [], array $modes = []): array
	{
		Items_Service_CsvImport::requireTransaction($this->getAdapter());
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$mediaDb = (new Application_Model_DbTable_Media(['db' => $adapter]))->setClientId($clientId);
		$result = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'replaced' => 0];
		$shopColumns = (bool)array_intersect(['shopid', 'shopcatid', 'shopcategory'], self::importColumns($rows));
		foreach($prepared as [$item, $data, $media, $listing, $plan]) {
			if($plan && $plan['unchanged']) {
				$identities[$data['sku']] = (int)$item['id'];
				$result['unchanged']++;
				continue;
			}
			if($item) {
				$id = (int)$item['id'];
				$this->updateItem($id, $data);
				if(isset($plan['changes']['lifecycle'])) $this->logLifecycle([[$id, ...$plan['changes']['lifecycle']]], 'import');
				$result['updated']++;
			} else {
				$id = (int)$this->addItem($data);
				$result['created']++;
			}
			$identities[$data['sku']] = $id;
			if($shopColumns) {
				$shop = array_replace($item ?: [], $data);
				$slugDb = (new Admin_Model_DbTable_Slug(['db' => $adapter]))->setClientId($clientId);
				$slug = $slugDb->getEntitySlug('shops', 'item', $id);
				$shopId = !empty($shop['shopcatid']) ? (int)$shop['shopid'] : 0;
				if($shopId <= 0 && in_array((string)($shop['lifecycle'] ?? ''), Items_Service_Publication::ENDED_LIFECYCLES, true)) $slugDb->retireSlug('shops', 'item', $id);
				else $slugDb->saveSlug('shops', 'item', $shopId, (int)($shop['shopcatid'] ?? 0), $id, !$slug || empty($slug['slug']) ? $data['sku'] : null);
			}
			foreach($this->mediaPlan($id, $media, $modes) as $type => $plan) {
				foreach($plan['create'] as $entry) $mediaDb->create($entry + ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => $type]);
				foreach($plan['update'] as $mediaId => $fields) $mediaDb->updateById($mediaId, $fields);
				foreach($plan['delete'] as $mediaId) $mediaDb->updateById($mediaId, ['deleted' => 1]);
				if($plan['create'] || $plan['update'] || $plan['delete']) $result['replaced']++;
			}
			if($listing !== null) {
				$listingDb = (new Ebay_Model_DbTable_Listing(['db' => $adapter]))->setClientId($clientId);
				$listingDb->deleteListingByItemID($id);
				if(!empty($listing['accountid'])) $listingDb->create($listing + ['itemid' => $id]);
			}
		}
		return $result;
	}

	// Changed stored values of an existing item; NULL and '' are the same empty text, decimals compare as numbers.
	protected function importChanges(array $item, array $data, array $columns, array $media, ?array $listing, array $row, array $modes = []): array
	{
		$changes = [];
		foreach(array_intersect_key($data, $columns) as $field => $value) {
			$old = $item[$field];
			$type = $columns[$field]['COLUMN_TYPE'];
			if(str_starts_with($type, 'decimal')) $same = $old === null || $value === null ? $old === $value : number_format((float)$old, 4, '.', '') === number_format((float)$value, 4, '.', '');
			elseif(preg_match('/^(?:tinyint|int)\b/', $type)) $same = $old === null || $value === null ? $old === $value : (int)$old === (int)$value;
			else $same = (string)$old === (string)$value;
			if(!$same) $changes[$field] = [$old, $value];
		}
		$unchanged = !$changes && $listing === null;
		$mediaCounts = $titles = $invalid = [];
		foreach($this->mediaPlan((int)$item['id'], $media, $modes) as $type => $plan) {
			$mediaCounts[self::MEDIA_LISTS[$type]] = array_intersect_key($plan, array_flip(['added', 'updated', 'unchanged', 'kept', 'removed']));
			$titles += $plan['titles'];
			$invalid = array_merge($invalid, $plan['invalid']);
			if($plan['added'] || $plan['updated'] || $plan['removed']) $unchanged = false;
		}
		// Shop columns also repair a missing or outdated slug of an otherwise unchanged item.
		if($unchanged && array_intersect(['shopid', 'shopcatid', 'shopcategory'], array_keys($row))) {
			$slug = (new Admin_Model_DbTable_Slug(['db' => $this->getAdapter()]))->setClientId($this->getClientId())->getEntitySlug('shops', 'item', (int)$item['id']);
			$shopId = !empty($item['shopcatid']) ? (int)$item['shopid'] : 0;
			if($shopId ? !$slug || empty($slug['slug']) || (int)$slug['shopid'] !== $shopId || (int)$slug['parentid'] !== (int)$item['shopcatid'] : (bool)$slug) $unchanged = false;
		}
		return ['changes' => $changes, 'unchanged' => $unchanged, 'media' => $mediaCounts, 'titles' => $titles, 'invalid' => $invalid];
	}

	/**
	 * What an import does to the image and download lists of an item, for the preview and for saving alike. In mode add
	 * (the default) the listed files are added or updated and every other entry stays; in mode replace the list becomes
	 * exactly the delivered one, so an empty list removes all entries. A listed file keeps its row with description and
	 * target. An empty title or download fact leaves the stored one; an empty order keeps the position in mode add, where a
	 * new entry goes to the end, and follows the column in mode replace. Removed entries are only hidden, files are never
	 * deleted. 'titles' names the kept stored values of empty cells by column, 'invalid' the columns of a validity that ends
	 * before it begins together with the stored date.
	 */
	private function mediaPlan(int $id, array $media, array $modes): array
	{
		$plans = [];
		foreach($media as $type => $entries) {
			$replace = ($modes[self::MEDIA_LISTS[$type]] ?? 'add') === 'replace';
			$stored = $duplicates = [];
			$rows = $this->getAdapter()->fetchAll('SELECT id, url, title, ordering, '.implode(', ', Application_Service_Documents::DOWNLOAD_FACTS).' FROM media WHERE parentid = ? AND clientid = ? AND module = ? AND controller = ? AND type = ? AND deleted = 0 ORDER BY ordering, id', [$id, $this->getClientId(), 'items', 'item', $type]);
			foreach($rows as $row) {
				if(isset($stored[$row['url']])) $duplicates[] = $row;
				else $stored[$row['url']] = $row;
			}
			$next = max([0, ...array_map('intval', array_column($rows, 'ordering'))]) + 1;
			$plan = ['create' => [], 'update' => [], 'delete' => [], 'added' => 0, 'updated' => 0, 'unchanged' => 0, 'kept' => 0, 'removed' => 0, 'titles' => [], 'invalid' => []];
			foreach($entries as $entry) {
				$row = $stored[$entry['url']] ?? null;
				unset($stored[$entry['url']]);
				$title = $entry['title'] ?? ($row ? (string)$row['title'] : '');
				if($entry['title'] === null && $title !== '') $plan['titles'][$entry['column']] = $title;
				$ordering = $replace || $entry['explicit'] ? (int)$entry['ordering'] : ($row ? (int)$row['ordering'] : $next++);
				// The download facts of the file, the stored ones where the file delivers none.
				$facts = [];
				foreach($entry['facts'] ?? [] as $fact => $value) $facts[$fact] = $value;
				foreach($entry['keptFacts'] ?? [] as $fact => $column) if(($row[$fact] ?? null) !== null && $row[$fact] !== '') $plan['titles'][$column] = (string)$row[$fact];
				$from = array_key_exists('validfrom', $facts) ? $facts['validfrom'] : ($row['validfrom'] ?? null);
				$until = array_key_exists('validuntil', $facts) ? $facts['validuntil'] : ($row['validuntil'] ?? null);
				if($from !== null && $until !== null && $until < $from) $plan['invalid'][] = $entry['prefix'].(array_key_exists('validuntil', $facts) ? 'validuntil' : 'validfrom');
				if(!$row) {
					$plan['create'][] = ['url' => $entry['url'], 'title' => $title, 'ordering' => $ordering] + $facts;
					$plan['added']++;
				} elseif((string)$row['title'] !== $title || (int)$row['ordering'] !== $ordering || array_diff_assoc(array_map('strval', $facts), array_map('strval', array_intersect_key($row, $facts)))) {
					$plan['update'][(int)$row['id']] = ['title' => $title, 'ordering' => $ordering] + $facts;
					$plan['updated']++;
				} else $plan['unchanged']++;
			}
			$rest = [...array_values($stored), ...$duplicates];
			if($replace) $plan['delete'] = array_map(static fn($row) => (int)$row['id'], $rest);
			$plan[$replace ? 'removed' : 'kept'] = count($rest);
			$plans[$type] = $plan;
		}
		return $plans;
	}

	// The stored item field of an import column: a name or category path alias stands for its reference field.
	public static function importField(string $column): string
	{
		return self::IMPORT_NAME_REFERENCES[$column][0] ?? self::IMPORT_CATEGORY_PATHS[$column] ?? $column;
	}

	protected function importReference(array $references, string $label, string $value, int $line, string $field): int
	{
		return Items_Service_CsvImport::named($references, $references, $label, $value, null, $line, $field);
	}

	// The path "A > B" of category $id of $type, or null if it is none of them.
	protected function importCategoryPath(array $categories, int $id, string $type, int $shopId): ?string
	{
		$titles = [];
		for($current = $id, $depth = 0; $current !== 0; $current = (int)$category['parentid']) {
			$category = $categories[$current] ?? null;
			if(!$category || $category['type'] !== $type || ($type === 'shop' && (int)$category['shopid'] !== $shopId) || ++$depth > 32) return null;
			array_unshift($titles, (string)$category['title']);
		}
		return implode(' > ', $titles);
	}

	// The technical group each item row of a file assigns (0: none), by planned item ID, for the checks planned before the
	// items: the choices of attributes. An empty cell of a stored item keeps its group unless it is cleared; a path that
	// fails assigns nothing here, as its item row reports it.
	public function importGroups(array $rows, array $identities, ?array $clear): array
	{
		$groups = [];
		$categories = null;
		foreach($rows as $row) {
			$id = (int)($identities[$row['sku'] ?? '']['id'] ?? 0);
			if($id === 0 || !isset($row['technicalgroup']) || !is_string($row['technicalgroup']) || isset($row['techgroupid'])) continue;
			if(trim($row['technicalgroup']) === '' && $id > 0 && !in_array('techgroupid', $clear ?? ['techgroupid'], true)) continue;
			$categories ??= Items_Service_CsvImport::references($this->getAdapter(), $this->getClientId(), 'category');
			try { $groups[$id] = trim($row['technicalgroup']) === '' ? 0 : $this->importCategory($categories, $row['technicalgroup'], 'technical', 0, (int)($row['_line'] ?? 0)); }
			catch(Items_Service_ImportValueError $e) { continue; }
		}
		return $groups;
	}

	protected function importCategory(array $categories, string $path, string $type, int $shopId, int $line): int
	{
		if($path === '') return 0;
		$parent = 0;
		foreach(explode(' > ', $path) as $title) {
			$matches = array_values(array_filter($categories, static fn($category) => (int)$category['parentid'] === $parent && $category['title'] === $title && $category['type'] === $type && ($type !== 'shop' || (int)$category['shopid'] === $shopId)));
			if(count($matches) === 1) { $parent = (int)$matches[0]['id']; continue; }
			if($type === 'technical') throw new Items_Service_ImportValueError('CSV row '.$line.': unknown or ambiguous technical group', $matches ? 'technicalgroup_ambiguous' : 'technicalgroup_missing', 'technicalgroup', ['segment' => $title]);
			throw new Items_Service_ImportValueError('CSV row '.$line.': unknown or ambiguous '.$type.' category', $matches ? 'category_ambiguous' : 'category_missing', $type === 'shop' ? 'shopcategory' : 'category', ['segment' => $title, 'shop' => (string)$shopId]);
		}
		return $parent;
	}

	// Whether an import column belongs to an image or download entry: its file, title and order, and the facts of a download.
	public static function mediaColumn(string $column): bool
	{
		return (bool)preg_match('/^(?:(?:image|media)\d*(?:url|title|ordering)|media\d*(?:'.implode('|', Application_Service_Documents::DOWNLOAD_FACTS).'))$/D', $column);
	}

	// The delivered image and download entries. An empty title or download fact is null (keep the stored one) unless its
	// column is in $clear; without $clear (the CSV contract before the preview) empty cells clear. The facts of a download
	// are checked as on the media tab; a validity may also be given as DD.MM.YYYY.
	protected function importMedia(array $row, array $columns, int $clientId, int $line, ?Items_Service_ImportValidation $validation = null, ?array $clear = null): array
	{
		$media = [];
		$languages = null;
		foreach(['image' => ['image', 'images'], 'media' => ['download', 'downloads']] as $prefix => [$type, $directory]) {
			$seen = [];
			$metadata = ['title', 'ordering', ...($type === 'download' ? Application_Service_Documents::DOWNLOAD_FACTS : [])];
			foreach($row as $field => $url) {
				if(!preg_match('/^'.$prefix.'(\d*)url$/D', $field, $match)) continue;
				if(!isset($media[$type])) $media[$type] = [];
				try {
					$index = $match[1];
					if($url === '') {
						foreach($metadata as $name) if(($row[$prefix.$index.$name] ?? '') !== '') throw new Items_Service_ImportValueError('CSV row '.$line.': media metadata without a file reference ('.$field.')', 'media_metadata', $field);
						continue;
					}
					$client = (string)$clientId;
					$path = realpath(BASE_PATH).'/media/'.substr($client, 0, 1).'/'.(strlen($client) > 1 ? substr($client, 1, 1) : '0').'/'.$client.'/'.$directory;
					try { DEEC_Emailattachment::checkPath($path.'/'.$url); }
					catch(InvalidArgumentException $e) { throw new Items_Service_ImportValueError('CSV row '.$line.': invalid '.$type.' path ('.$field.')', $type === 'image' ? 'image_path' : 'media_path', $field); }
					$base = realpath($path);
					$file = $base ? realpath($base.'/'.$url) : false;
					if(!$base || !$file || !is_file($file) || !is_readable($file) || strpos($file, $base.DIRECTORY_SEPARATOR) !== 0) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid or missing '.$type.' reference ('.$field.')', $type === 'image' ? 'image_missing' : 'media_missing', $field);
					if($type === 'image' && !str_starts_with((string)(new finfo(FILEINFO_MIME_TYPE))->file($file), 'image/')) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid image file ('.$field.')', 'media_type', $field);
					if(isset($seen[$file])) throw new Items_Service_ImportValueError('CSV row '.$line.': duplicate '.$type.' reference ('.$field.')', 'media_duplicate', $field);
					$seen[$file] = true;
					$title = $row[$prefix.$index.'title'] ?? '';
					$explicit = ($row[$prefix.$index.'ordering'] ?? '') !== '';
					$entry = ['url' => $url, 'title' => $title !== '' || $clear === null || in_array($prefix.$index.'title', $clear, true) ? $title : null, 'ordering' => $explicit ? $row[$prefix.$index.'ordering'] : ($index === '' ? count($media[$type]) + 1 : $index)];
					$entry = Items_Service_CsvImport::values($entry, $columns, $line) + ['explicit' => $explicit, 'column' => $prefix.$index.'title', 'prefix' => $prefix.$index];
					if($entry['ordering'] < 0) throw new Items_Service_ImportValueError('CSV row '.$line.': invalid media ordering', 'media_order', $prefix.$index.'ordering');
					foreach(array_slice($metadata, 2) as $fact) {
						$column = $prefix.$index.$fact;
						if(!array_key_exists($column, $row)) continue;
						$value = trim((string)$row[$column]);
						if($value === '' && $clear !== null && !in_array($column, $clear, true)) {
							$entry['keptFacts'][$fact] = $column;
							continue;
						}
						try {
							if($value !== '' && in_array($fact, ['validfrom', 'validuntil'], true)) $value = Items_Service_ItemSupplier::date($value);
							$languages ??= (new Application_Model_DbTable_Language())->setClientId($clientId)->getLanguages();
							$entry['facts'][$fact] = Application_Service_Documents::downloadFacts([$fact => (string)$value], $languages)[$fact];
						} catch(DomainException $e) {
							throw new Items_Service_ImportValueError('CSV row '.$line.': invalid download '.$fact.' ('.$column.')', in_array($fact, ['validfrom', 'validuntil'], true) ? 'media_date' : 'media_'.$fact, $column);
						}
					}
					$media[$type][] = $entry;
				} catch(Items_Service_ImportValueError $e) {
					if($validation === null) throw $e;
					$errorField = in_array($e->field, ['url', 'title', 'ordering'], true) ? $prefix.$index.$e->field : ($e->field ?: $field);
					$validation->add($row, $errorField, $e->reason, $e->context, $e->getMessage());
				}
			}
			foreach(array_keys($row) as $field) {
				if(preg_match('/^'.$prefix.'(\d*)(?:'.implode('|', $metadata).')$/D', $field, $match) && !array_key_exists($prefix.$match[1].'url', $row)) {
					if($validation === null) throw new Items_Service_ImportValueError('CSV media metadata requires a matching URL column', 'media_metadata', $field);
					$validation->add($row, $field, 'media_metadata');
				}
			}
		}
		return $media;
	}

	public function getItem($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));

		return $row ? $row->toArray() : null;
	}

	public function getItemForEdit($id)
	{
		$id = (int)$id;

		$where = [];
		$where[] = $this->getAdapter()->quoteInto('id = ?', $id);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->getClientId());
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);

		$row = $this->fetchRow($where);

		return $row ? $row->toArray() : null;
	}

	public function getItemBySKU($sku)
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('sku = ?', $sku);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->getClientId());
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchRow($where);
		return $data ? $data->toArray() : $data;
	}

	public function getItems($ids)
	{
		$where = $this->getAdapter()->quoteInto('sku IN (?)', $ids);
		$data = $this->fetchAll($where);
		if (!$row) {
			throw new Exception("Could not find row $ids");
		}
		return $row->toArray();
	}

	public function getItemsByCategory($catid)
	{
		$catid = (int)$catid;
		$where = $this->getAccessWhere();
		$where[] = $this->getAdapter()->quoteInto('catid = ?', $catid);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$row = $this->fetchAll($where);
		if (!$row) {
			throw new Exception("Could not find row $catid");
		}
		return $row->toArray();
	}

	// Whether an item of the tenant still uses the brand, series or technical product group.
	public function isAssigned(string $field, int $id, int $clientId): bool
	{
		if(!in_array($field, ['brandid', 'seriesid', 'techgroupid'], true)) throw new InvalidArgumentException('Invalid item assignment');
		return (bool)$this->getAdapter()->fetchOne('SELECT 1 FROM item WHERE clientid = ? AND '.$field.' = ? AND deleted = 0 LIMIT 1', [$clientId, $id]);
	}

	public function getLatestItems()
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->getClientId());
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchAll($where, 'id DESC', 5);
		return $data;
	}

	public function getVariants(int $parentId)
	{
		$select = $this->select()
			->where('parentid = ?', $parentId)
			->where('clientid = ?', $this->getClientId())
			->where('deleted = ?', 0)
			->order('sku ASC');

		return $this->fetchAll($select);
	}

	public function addItem($data)
	{
		$data['clientid'] = $this->getClientId();
		$data['created'] = $this->_date;
		$data['createdby'] = $this->_user['id'];
		$this->insert($data);
		return $this->getAdapter()->lastInsertId();
	}

	public function updateItem($id, $data)
	{
		$id = (int)$id;
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById($id, $data);
	}

	protected function prepareCopyData(array $data): array
	{
		$data = parent::prepareCopyData($data);

		$data['inventory'] = 1;
		$data['pinned'] = 0;

		return $data;
	}

	public function canDelete(array $row): bool
	{
		$itemId = (int)($row['id'] ?? 0);

		if($itemId <= 0) {
			return false;
		}

		$stockDb = new Items_Model_DbTable_Itemstock();
		$stock = $stockDb->getTotalsByItemId($itemId);

		return (float)$stock['quantity'] === 0.0
			&& (float)$stock['reserved'] === 0.0
			&& (float)$stock['incoming'] === 0.0;
	}

	public function deleteItem($id)
	{
		$id = (int)$id;
		$data = array('deleted' => 1);
		$this->updateById($id, $data);
	}

	// $aliasIds are items a former or other number names exactly; they are found besides the word matches and come first.
	public function suggestItems(string $keyword, int $clientId, int $limit = 10, array $aliasIds = []): array {
		$db = $this->getAdapter();

		$select = $this->select()
			->from(
				['i' => $this->_name],
				[
					'id',
					'sku',
					'title',
					'manufacturersku',
					'price',
					'lifecycle',
					'discontinuedate',
					'purchaseenabled',
					'salesenabled',
					'quantity' => new Zend_Db_Expr(
						'(
							SELECT COALESCE(SUM(s.quantity), 0)
							FROM itemstock AS s
							WHERE s.itemid = i.id
							AND s.clientid = i.clientid
						)'
					),
				]
			)
			->where('i.clientid = ?', $clientId)
			->where('i.deleted = ?', 0)
			->limit($limit);

		$aliasIds = array_values(array_unique(array_filter(array_map('intval', $aliasIds), static fn($id) => $id > 0)));
		$matches = [];
		$words = preg_split('/\s+/', trim($keyword));

		foreach ($words as $word) {
			if ($word === '') {
				continue;
			}

			$like = '%' . $word . '%';

			$matches[] = '(
					i.id LIKE ' . $db->quote($like) . '
					OR i.sku LIKE ' . $db->quote($like) . '
					OR i.manufacturersku LIKE ' . $db->quote($like) . '
					OR i.title LIKE ' . $db->quote($like) . '
					OR i.description LIKE ' . $db->quote($like) . '
				)';
		}

		$alias = $aliasIds ? $db->quoteInto('i.id IN (?)', $aliasIds) : '';
		$condition = $matches ? implode(' AND ', $matches) : '';
		$select->where($condition !== '' && $alias !== '' ? '(' . $condition . ') OR ' . $alias : ($condition !== '' ? $condition : ($alias !== '' ? $alias : '1 = 0')));
		// An exact former number comes first; items not regularly available stay findable but come after the current range.
		$select->order(array_merge($alias !== '' ? [new Zend_Db_Expr($alias . ' DESC')] : [], [new Zend_Db_Expr("i.lifecycle IN ('active', 'phasing_out') DESC"), 'i.title ASC']));

		$rows = $this->fetchAll($select);
		$items = [];

		foreach ($rows as $row) {
			$subtitle = [];
			$values = $row->toArray();

			if ((string)$row->manufacturersku !== '') {
				$subtitle[] = (string)$row->manufacturersku;
			}

			$subtitle[] = (string)$row->price;

			$items[] = [
				'id' => (int)$row->id,
				'sku' => (string)$row->sku,
				'title' => (string)$row->title,
				'subtitle' => implode(' · ', $subtitle),
				'quantity' => (string)$row->quantity,
				'lifecycle' => (string)$row->lifecycle,
				'discontinuedate' => (string)$row->discontinuedate,
				'purchaseblocked' => Items_Model_Entity_Item::tradeBlocked($values, 'purchase'),
				'salesblocked' => Items_Model_Entity_Item::tradeBlocked($values, 'sales'),
			];
		}

		return $items;
	}
}
