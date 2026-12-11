<?php

class Items_Model_DbTable_Item extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'item';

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

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function importCsv($stream, string $separator = ',', string $enclosure = '"'): array
	{
		$rows = Items_Service_CsvImport::read($stream, $separator, $enclosure, ['sku']);
		return Items_Service_CsvImport::transaction($this->getAdapter(), $this->getClientId(), $this->importTables($rows), function() use ($rows) {
			return $this->saveImport($this->prepareImport($rows), $rows);
		});
	}

	public function importTables(array $rows): array
	{
		$tables = ['item'];
		if(preg_grep('/^(?:image|media)\d*url$/D', array_keys($rows[0]))) $tables[] = 'media';
		if(array_intersect(['shopid', 'shopcatid', 'shopcategory'], array_keys($rows[0]))) $tables = array_merge($tables, ['slug', 'slugredirect']);
		if(array_key_exists('ebayuserid', $rows[0])) $tables[] = 'ebaylisting';
		return $tables;
	}

	public function prepareImport(array $rows, array $attributeValues = []): array
	{
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$items = Items_Service_CsvImport::items($adapter, $clientId, array_column($rows, 'sku'));
		$skuKeys = Items_Service_CsvImport::skuKeys($adapter, array_column($rows, 'sku'));
		$columns = Items_Service_CsvImport::columns($adapter, 'item');
		$mediaColumns = Items_Service_CsvImport::columns($adapter, 'media');
		$allowed = array_diff_key($columns, array_flip(['id', 'clientid', 'parentid', 'created', 'createdby', 'modified', 'modifiedby', 'locked', 'lockedtime', 'deleted']));
		$attributeDb = (new Items_Model_DbTable_Itematr(['db' => $adapter]))->setClientId($clientId);
		$references = [];
		$load = function(string $table) use (&$references, $adapter, $clientId): array {
			if(!isset($references[$table])) $references[$table] = Items_Service_CsvImport::references($adapter, $clientId, $table);
			return $references[$table];
		};
		$referencesByField = ['catid' => ['category', 'id'], 'shopcatid' => ['category', 'id'], 'shopid' => ['shop', 'id'], 'taxid' => ['taxrate', 'id'], 'uomid' => ['uom', 'id'], 'manufacturerid' => ['manufacturer', 'id'], 'warehouseid' => ['warehouse', 'id'], 'deliverytime' => ['deliverytime', 'title'], 'deliverytimeoos' => ['deliverytime', 'title']];
		$aliases = ['manufacturer' => ['manufacturerid', 'name'], 'tax' => ['taxid', 'rate'], 'uom' => ['uomid', 'title']];
		$prepared = [];
		$seen = [];
		foreach($rows as $row) {
			$line = $row['_line'];
			$sku = $row['sku'];
			// Detect duplicate new SKUs using the live database collation as well.
			$key = $skuKeys[$sku];
			if(isset($seen[$key])) throw new InvalidArgumentException('CSV row '.$line.': duplicate item SKU');
			$seen[$key] = true;
			$item = $items[$sku] ?? null;
			if($item && isset($seen['id:'.$item['id']])) throw new InvalidArgumentException('CSV row '.$line.': duplicate item identity');
			if($item) $seen['id:'.$item['id']] = true;
			$placeholders = $item ? array_column($attributeDb->getPositions((int)$item['id'])->toArray(), 'description', 'title') : [];
			if(array_key_exists($sku, $attributeValues)) $placeholders = $attributeValues[$sku];
			$placeholders = array_replace($placeholders, array_diff_key($row, ['_line' => true]));
			$row = Items_Service_CsvImport::placeholders($row, $placeholders);
			$row['sku'] = $item ? $item['sku'] : $sku;
			$shopId = (int)($item['shopid'] ?? 0);
			if(array_key_exists('shopid', $row)) {
				$shopId = Items_Service_CsvImport::values(['shopid' => $row['shopid']], $columns, $line)['shopid'];
				if($shopId === 0) unset($row['shopcategory'], $row['shopcatid']);
			}
			foreach($aliases as $alias => [$field, $label]) {
				if(!array_key_exists($alias, $row)) continue;
				if(array_key_exists($field, $row)) throw new InvalidArgumentException('CSV row '.$line.': duplicate reference '.$field);
				$table = $referencesByField[$field][0];
				$row[$field] = $this->importReference($load($table), $label, $row[$alias], $line, $alias);
			}
			foreach(['category' => 'catid', 'shopcategory' => 'shopcatid'] as $alias => $field) {
				if(!array_key_exists($alias, $row)) continue;
				if(array_key_exists($field, $row)) throw new InvalidArgumentException('CSV row '.$line.': duplicate reference '.$field);
				$row[$field] = $this->importCategory($load('category'), $row[$alias], $field === 'catid' ? 'item' : 'shop', $shopId, $line);
			}
			foreach(['deliverytime', 'deliverytimeoos'] as $field) {
				if(!isset($row[$field]) || $row[$field] === '') continue;
				$times = $load('deliverytime');
				if(!ctype_digit((string)$row[$field]) || in_array($row[$field], array_column($times, 'title'), true)) $row[$field] = $this->importReference($times, 'title', $row[$field], $line, $field);
			}
			$data = Items_Service_CsvImport::values(array_intersect_key($row, $allowed), $columns, $line);
			$data = Items_Service_CsvImport::discount($data, $row['dewawidiscount'] ?? '', $line);
			foreach($referencesByField as $field => [$table]) {
				if(!isset($data[$field]) || $data[$field] === 0) continue;
				$matches = array_column($load($table), null, 'id');
				$reference = $matches[$data[$field]] ?? null;
				if(!$reference || ($field === 'catid' && $reference['type'] !== 'item') || ($field === 'shopcatid' && ($reference['type'] !== 'shop' || (int)$reference['shopid'] !== (int)($data['shopid'] ?? $item['shopid'] ?? 0)))) throw new InvalidArgumentException('CSV row '.$line.': invalid reference '.$field);
			}
			if(isset($data['currency'])) $data['currency'] = Items_Service_CsvImport::currency($data['currency'], $load('currency'), $line);
			if(isset($data['type']) && !in_array($data['type'], ['', 'stockItem', 'deliveryItem', 'service'], true)) throw new InvalidArgumentException('CSV row '.$line.': invalid item type');
			if(!$item) {
				$data += ['catid' => 0, 'shopid' => 0, 'currency' => 'EUR', 'inventory' => 1];
				if(!array_key_exists('taxid', $data)) {
					$taxrates = $load('taxrate');
					usort($taxrates, static fn($a, $b) => $a['ordering'] <=> $b['ordering']);
					if(!$taxrates) throw new InvalidArgumentException('CSV row '.$line.': no default tax rate');
					$data['taxid'] = (int)$taxrates[0]['id'];
				}
			}
			try { $data = (new Items_Service_ShopAssignment($clientId, $adapter))->normalize($data, $item ?: []); }
			catch(InvalidArgumentException $e) { throw new InvalidArgumentException('CSV row '.$line.': '.$e->getMessage(), 0, $e); }
			$media = $this->importMedia($row, $mediaColumns, $clientId, $line);
			$listing = null;
			if(array_key_exists('ebayuserid', $row) && $row['ebayuserid'] !== '') {
				$listing = [];
				if($row['ebayuserid'] !== '0') $listing['accountid'] = $this->importReference($load('ebayaccount'), 'userid', $row['ebayuserid'], $line, 'ebayuserid');
				foreach(['ebaycategory1' => 'category1', 'ebaycategory2' => 'category2', 'ebaystorecategory1' => 'ebaystorecategory1', 'ebaystorecategory2' => 'ebaystorecategory2'] as $source => $target) if(isset($row[$source])) $listing[$target] = $row[$source];
				$listing = Items_Service_CsvImport::values($listing, Items_Service_CsvImport::columns($adapter, 'ebaylisting'), $line);
			}
			$prepared[] = [$item, $data, $media, $listing];
		}

		return $prepared;
	}

	public function saveImport(array $prepared, array $rows, array &$identities = []): array
	{
		Items_Service_CsvImport::requireTransaction($this->getAdapter());
		$adapter = $this->getAdapter();
		$clientId = $this->getClientId();
		$mediaDb = (new Application_Model_DbTable_Media(['db' => $adapter]))->setClientId($clientId);
		$result = ['created' => 0, 'updated' => 0, 'replaced' => 0];
		foreach($prepared as [$item, $data, $media, $listing]) {
			if($item) {
				$id = (int)$item['id'];
				$this->updateItem($id, $data);
				$result['updated']++;
			} else {
				$id = (int)$this->addItem($data);
				$result['created']++;
			}
			$identities[$data['sku']] = $id;
			if(array_intersect(['shopid', 'shopcatid', 'shopcategory'], array_keys($rows[0]))) {
				$shop = array_replace($item ?: [], $data);
				$slugDb = (new Admin_Model_DbTable_Slug(['db' => $adapter]))->setClientId($clientId);
				$slug = $slugDb->getEntitySlug('shops', 'item', $id);
				$shopId = !empty($shop['shopcatid']) ? (int)$shop['shopid'] : 0;
				$slugDb->saveSlug('shops', 'item', $shopId, (int)($shop['shopcatid'] ?? 0), $id, !$slug || empty($slug['slug']) ? $data['sku'] : null);
			}
			foreach($media as $type => $entries) {
				$where = ['parentid = ?' => $id, 'module = ?' => 'items', 'controller = ?' => 'item', 'type = ?' => $type, 'clientid = ?' => $clientId, 'deleted = ?' => 0];
				$mediaDb->update(['deleted' => 1], $where);
				foreach($entries as $entry) $mediaDb->create($entry + ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => $type]);
				$result['replaced']++;
			}
			if($listing !== null) {
				$listingDb = (new Ebay_Model_DbTable_Listing(['db' => $adapter]))->setClientId($clientId);
				$listingDb->deleteListingByItemID($id);
				if(!empty($listing['accountid'])) $listingDb->create($listing + ['itemid' => $id]);
			}
		}
		return $result;
	}

	protected function importReference(array $references, string $label, string $value, int $line, string $field): int
	{
		if($value === '') return 0;
		$numeric = $label === 'rate' ? Items_Service_CsvImport::decimal($value, $line, $field) : null;
		$matches = array_values(array_filter($references, static fn($reference) => $numeric !== null ? (float)$reference[$label] === (float)$numeric : (string)$reference[$label] === $value));
		if(count($matches) !== 1) throw new InvalidArgumentException('CSV row '.$line.': unknown or ambiguous '.$field);
		return (int)$matches[0]['id'];
	}

	protected function importCategory(array $categories, string $path, string $type, int $shopId, int $line): int
	{
		if($path === '') return 0;
		$parent = 0;
		foreach(explode(' > ', $path) as $title) {
			$matches = array_values(array_filter($categories, static fn($category) => (int)$category['parentid'] === $parent && $category['title'] === $title && $category['type'] === $type && ($type !== 'shop' || (int)$category['shopid'] === $shopId)));
			if(count($matches) !== 1) throw new InvalidArgumentException('CSV row '.$line.': unknown or ambiguous '.$type.' category');
			$parent = (int)$matches[0]['id'];
		}
		return $parent;
	}

	protected function importMedia(array $row, array $columns, int $clientId, int $line): array
	{
		$media = [];
		foreach(['image' => ['image', 'images'], 'media' => ['download', 'downloads']] as $prefix => [$type, $directory]) {
			$seen = [];
			foreach($row as $field => $url) {
				if(!preg_match('/^'.$prefix.'(\d*)url$/D', $field, $match)) continue;
				if(!isset($media[$type])) $media[$type] = [];
				$index = $match[1];
				if($url === '') {
					if(($row[$prefix.$index.'title'] ?? '') !== '' || ($row[$prefix.$index.'ordering'] ?? '') !== '') throw new InvalidArgumentException('CSV row '.$line.': media metadata without a file reference ('.$field.')');
					continue;
				}
				$client = (string)$clientId;
				$path = realpath(BASE_PATH).'/media/'.substr($client, 0, 1).'/'.(strlen($client) > 1 ? substr($client, 1, 1) : '0').'/'.$client.'/'.$directory;
				try { DEEC_Emailattachment::checkPath($path.'/'.$url); }
				catch(InvalidArgumentException $e) { throw new InvalidArgumentException('CSV row '.$line.': invalid '.$type.' path ('.$field.')', 0, $e); }
				$base = realpath($path);
				$file = $base ? realpath($base.'/'.$url) : false;
				if(!$base || !$file || !is_file($file) || !is_readable($file) || strpos($file, $base.DIRECTORY_SEPARATOR) !== 0) throw new InvalidArgumentException('CSV row '.$line.': invalid or missing '.$type.' reference ('.$field.')');
				if($type === 'image' && !str_starts_with((string)(new finfo(FILEINFO_MIME_TYPE))->file($file), 'image/')) throw new InvalidArgumentException('CSV row '.$line.': invalid image file ('.$field.')');
				if(isset($seen[$file])) throw new InvalidArgumentException('CSV row '.$line.': duplicate '.$type.' reference ('.$field.')');
				$seen[$file] = true;
				$entry = ['url' => $url, 'title' => $row[$prefix.$index.'title'] ?? '', 'ordering' => isset($row[$prefix.$index.'ordering']) && $row[$prefix.$index.'ordering'] !== '' ? $row[$prefix.$index.'ordering'] : ($index === '' ? count($media[$type]) + 1 : $index)];
				$entry = Items_Service_CsvImport::values($entry, $columns, $line);
				if($entry['ordering'] < 0) throw new InvalidArgumentException('CSV row '.$line.': invalid media ordering');
				$media[$type][] = $entry;
			}
			foreach(array_keys($row) as $field) {
				if(preg_match('/^'.$prefix.'(\d*)(?:title|ordering)$/D', $field, $match) && !array_key_exists($prefix.$match[1].'url', $row)) throw new InvalidArgumentException('CSV media metadata requires a matching URL column');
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

	public function suggestItems(string $keyword, int $clientId, int $limit = 10): array {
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
			->order('i.title ASC')
			->limit($limit);

		$words = preg_split('/\s+/', trim($keyword));

		foreach ($words as $word) {
			if ($word === '') {
				continue;
			}

			$like = '%' . $word . '%';

			$select->where(
				'(
					i.id LIKE ' . $db->quote($like) . '
					OR i.sku LIKE ' . $db->quote($like) . '
					OR i.manufacturersku LIKE ' . $db->quote($like) . '
					OR i.title LIKE ' . $db->quote($like) . '
					OR i.description LIKE ' . $db->quote($like) . '
				)'
			);
		}

		$rows = $this->fetchAll($select);
		$items = [];

		foreach ($rows as $row) {
			$subtitle = [];

			if ((string)$row->manufacturersku !== '') {
				$subtitle[] = (string)$row->manufacturersku;
			}

			$subtitle[] = (string)$row->price;
			$subtitle[] = 'Bestand: ' . (string)$row->quantity;

			$items[] = [
				'id' => (int)$row->id,
				'sku' => (string)$row->sku,
				'title' => (string)$row->title,
				'subtitle' => implode(' · ', $subtitle),
			];
		}

		return $items;
	}
}
