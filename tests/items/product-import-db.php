<?php

// Reuse and execute the complete existing attribute suite on its isolated database.
require __DIR__.'/attribute-import-db.php';
$attributeChecks = $checks;
$checks = 0;
define('BASE_PATH', dirname($socket).'/files');
foreach(['itemopt', 'itemoptset', 'media', 'currency', 'taxrate', 'manufacturer', 'deliverytime', 'uom', 'warehouse', 'shop', 'slug', 'slugredirect', 'ebayaccount', 'ebaylisting', 'itemvariantopt', 'salesorderpos', 'itemrelation', 'client', 'permission', 'stockplanning', 'shopshippingclass', 'shopitemshipping', 'pricelist', 'itemprice', 'contact', 'itemsupplier', 'supplierterms', 'itemtext', 'language', 'itematrtemplate', 'itematrtemplateline', 'itematrtitletext'] as $table) {
	if(!preg_match('/CREATE TABLE (IF NOT EXISTS )?`'.$table.'` \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8(mb4)?;/s', $schema, $match)) throw new RuntimeException('Missing schema for '.$table);
	$adapter->query($match[0]);
}
// User 11 may view and edit items, purchase prices included through the item rights.
$adapter->insert('permission', ['userid' => 11, 'items' => json_encode(['item' => ['view', 'edit']]), 'clientid' => 7]);
class ProductImportAuditAdapter extends AttributeImportAuditAdapter
{
	public int $reads = 0;
	public array $stockWrites = [];
	public function query($sql, $bind = [])
	{
		if(preg_match('/^\s*(SELECT|SHOW|DESCRIBE)\b/i', (string)$sql)) $this->reads++;
		// A product import never books stock: no statement may write the stock, ledger or planning tables.
		if(preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b[^;]*?\b`?(itemstock|ledger|stockplanning)`?\b/is', (string)$sql)) $this->stockWrites[] = (string)$sql;
		return parent::query($sql, $bind);
	}
}
$adapter = new ProductImportAuditAdapter(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_attribute_import_test', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($adapter);
$itemDb = new Items_Model_DbTable_Item();
$optionDb = new Items_Model_DbTable_Itemopt();
$attributeDb = new Items_Model_DbTable_Itematr();
$adapter->insert('client', ['id' => 7]);
$adapter->insert('client', ['id' => 8]);
$adapter->insert('taxrate', ['id' => 1, 'name' => 'VAT', 'rate' => 19, 'clientid' => 7]);
$adapter->insert('currency', ['id' => 1, 'code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 1, 'name' => 'Maker', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 2, 'name' => 'Other', 'clientid' => 8]);
$adapter->insert('deliverytime', ['id' => 1, 'title' => 'In stock', 'clientid' => 7]);
$adapter->insert('item', ['id' => 50, 'catid' => 0, 'shopid' => 0, 'sku' => 'PRODUCT', 'title' => 'Before', 'price' => 20, 'currency' => 'EUR', 'clientid' => 7]);
$adapter->insert('item', ['id' => 51, 'catid' => 0, 'shopid' => 0, 'sku' => 'UNTOUCHED', 'title' => 'Untouched', 'clientid' => 7]);
$adapter->insert('salesorderpos', ['id' => 50, 'parentid' => 20, 'itemid' => 50, 'possetid' => 0, 'title' => 'Issued snapshot', 'price' => 123, 'clientid' => 7]);
$history = $adapter->fetchAll('SELECT * FROM salesorderpos');
$untouched = $adapter->fetchRow('SELECT * FROM item WHERE id = 51');
function productCsv($model, string $csv, string $separator = ';', string $enclosure = '"', bool $existing = false): array
{
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, $csv);
	rewind($stream);
	try { return $existing ? $model->importCsv($stream, $separator, $enclosure, null, true) : $model->importCsv($stream, $separator, $enclosure); }
	finally { fclose($stream); }
}
function productSnapshot(): array
{
	global $adapter;
	$result = [];
	foreach(['item', 'itematr', 'itematrset', 'itemopt', 'itemoptset', 'media', 'slug', 'slugredirect', 'ebaylisting', 'itemvariantopt', 'salesorderpos', 'itemrelation'] as $table) $result[$table] = $adapter->fetchAll('SELECT * FROM '.$table.' ORDER BY id');
	return $result;
}
function invalidProduct($model, string $csv, string $message, ?string $reason = null, bool $existing = false): void
{
	global $adapter;
	$before = productSnapshot();
	$writes = $adapter->writes;
	try { productCsv($model, $csv, ';', '"', $existing); throw new RuntimeException('Accepted '.$message); }
	catch(InvalidArgumentException $e) {
		checkImport(productSnapshot() === $before && $adapter->writes === $writes, $message.' changed data or attempted writes');
		if($reason !== null) checkImport($e instanceof Items_Service_ImportValidation && in_array($reason, array_column($e->report()['errors'], 'reason'), true), $message.' did not report '.$reason.': '.($e instanceof Items_Service_ImportValidation ? json_encode($e->report()['errors']) : $e->getMessage()));
	}
}
function productFailure($model, string $csv, string $trigger): void
{
	global $adapter;
	$before = productSnapshot();
	$adapter->query($trigger);
	try { productCsv($model, $csv); throw new RuntimeException('Injected failure did not run'); }
	catch(Zend_Db_Exception $e) { checkImport(productSnapshot() === $before && !$adapter->getConnection()->inTransaction(), 'Failure did not completely roll back'); }
	finally { $adapter->query('DROP TRIGGER product_import_failure'); }
	productCsv($model, $csv);
}

// Real files are created only inside the isolated runner's temporary directory.
$images = BASE_PATH.'/media/7/0/7/images';
$downloads = BASE_PATH.'/media/7/0/7/downloads';
mkdir($images, 0700, true);
mkdir($downloads, 0700, true);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
for($i = 1; $i <= 10; $i++) {
	file_put_contents($images.'/'.$i.'.png', $png);
	$adapter->insert('media', ['parentid' => 50, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => $i.'.png', 'clientid' => 7]);
}
file_put_contents($downloads.'/manual.pdf', '%PDF-test');
$adapter->insert('media', ['parentid' => 50, 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'url' => 'old.pdf', 'clientid' => 7]);
// Another tenant's row with the same parent and a URL the import keeps and reorders.
$adapter->insert('media', ['parentid' => 50, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => '2.png', 'title' => 'Fremd', 'ordering' => 9, 'clientid' => 8]);
$mediaBefore = $adapter->fetchAll('SELECT * FROM media ORDER BY id');
productCsv($itemDb, "sku;title;extra\nPRODUCT;Changed;technical\n");
checkImport($mediaBefore === $adapter->fetchAll('SELECT * FROM media ORDER BY id') && $itemDb->getItem(50)['price'] === '20.0000', 'Omitted fields/media changed');
// An identical re-import writes nothing and keeps the modification history; the CSV contract itself is unchanged.
$writes = $adapter->writes; $stored = $itemDb->getItem(50);
$repeat = productCsv($itemDb, "sku;title;extra\nPRODUCT;Changed;technical\n");
checkImport($repeat['unchanged'] === 1 && $repeat['updated'] === 0 && $adapter->writes === $writes && $itemDb->getItem(50) === $stored, 'Identical CSV item re-import wrote the item: '.json_encode($repeat));
// The id column only confirms the item of the SKU in this tenant: it never selects the row to write.
$adapter->insert('item', ['id' => 52, 'catid' => 0, 'shopid' => 0, 'sku' => 'FOREIGN-ID', 'title' => 'Foreign', 'clientid' => 8]);
$adapter->insert('item', ['id' => 53, 'catid' => 0, 'shopid' => 0, 'sku' => 'DELETED-ID', 'title' => 'Deleted', 'clientid' => 7, 'deleted' => 1]);
$confirmed = productCsv($itemDb, "id;sku;title\n50;PRODUCT;Confirmed\n");
checkImport($confirmed['updated'] === 1 && $itemDb->getItem(50)['title'] === 'Confirmed' && (int)$itemDb->getItem(50)['id'] === 50, 'Matching id cross-check did not update the item');
productCsv($itemDb, "id;sku;title\n;PRODUCT;Changed\n");
checkImport($itemDb->getItem(50)['title'] === 'Changed', 'An empty id cell blocked the SKU update');
foreach(["id;sku;title\n51;PRODUCT;Other item\n" => 'other item id', "id;sku;title\n52;PRODUCT;Foreign\n" => 'foreign tenant id', "id;sku;title\n53;PRODUCT;Deleted\n" => 'deleted item id', "id;sku;title\n52;FOREIGN-ID;Foreign\n" => 'foreign item SKU and id', "id;sku;title\n53;DELETED-ID;Revived\n" => 'deleted item SKU and id', "id;sku;title\n50;NEW-WITH-ID;New\n" => 'new item with an id'] as $csv => $message) invalidProduct($itemDb, $csv, $message, 'id_mismatch');
invalidProduct($itemDb, "id;sku;title\n50x;PRODUCT;Bad\n", 'non-integer id', 'integer');
invalidProduct($itemDb, "id;sku;title\n-50;PRODUCT;Bad\n", 'negative id', 'integer');
checkImport($adapter->fetchOne('SELECT title FROM item WHERE id = 52') === 'Foreign' && (int)$adapter->fetchOne('SELECT deleted FROM item WHERE id = 53') === 1, 'Foreign or deleted item changed');
// Only existing items: an unknown SKU is a row error and nothing of the file is saved, otherwise rows update as usual.
invalidProduct($itemDb, "sku;title\nPRODUCT;Existing only\nNOT-THERE;Would be new\n", 'unknown SKU in existing-only mode', 'item_missing', true);
invalidProduct($itemDb, "sku;title\nFOREIGN-ID;Foreign\n", 'foreign SKU in existing-only mode', 'item_missing', true);
invalidProduct($itemDb, "sku;title\nDELETED-ID;Deleted\n", 'deleted SKU in existing-only mode', 'item_missing', true);
$only = productCsv($itemDb, "sku;title\nPRODUCT;Existing only\n", ';', '"', true);
checkImport($only['updated'] === 1 && $only['created'] === 0 && $itemDb->getItem(50)['title'] === 'Existing only', 'Existing-only mode did not update a known item: '.json_encode($only));
productCsv($itemDb, "sku;title\nPRODUCT;Changed\n");
$headers = ['sku']; $values = ['PRODUCT'];
for($i = 1; $i <= 8; $i++) { $headers[] = 'image'.$i.'url'; $values[] = $i.'.png'; }
$eight = implode(';', $headers)."\n".implode(';', $values)."\n";
productCsv($itemDb, $eight);
$mediaDb = new Application_Model_DbTable_Media();
checkImport(count($mediaDb->getMediaByContext('items', 'item', 50, 'image')) === 8 && count($mediaDb->getMediaByContext('items', 'item', 50, 'download')) === 1, 'Ten images did not become eight independently of downloads');
productCsv($itemDb, $eight);
checkImport(count($mediaDb->getMediaByContext('items', 'item', 50, 'image')) === 8, 'Repeated image replacement duplicated active rows');
// A file that stays listed keeps its row with description and target; only title and order change, unlisted rows are soft-deleted.
$adapter->update('media', ['description' => 'Kept description', 'target' => 'https://example.invalid/kept'], ["parentid = 50", "clientid = 7", "type = 'image'", "url = '2.png'", 'deleted = 0']);
$imageRows = static fn(): array => array_column($adapter->fetchAll("SELECT * FROM media WHERE parentid = 50 AND clientid = 7 AND type = 'image' ORDER BY id"), null, 'id');
$imagesBefore = $imageRows();
$activeBefore = array_column(array_filter($imagesBefore, static fn(array $row): bool => !(int)$row['deleted']), 'id', 'url');
$kept = "sku;image1url;image1title;image2url\nPRODUCT;2.png;Front;1.png\n";
productCsv($itemDb, $kept);
$imagesAfter = $imageRows();
$active = array_values(array_filter($imagesAfter, static fn(array $row): bool => !(int)$row['deleted']));
checkImport(array_keys($imagesAfter) === array_keys($imagesBefore) && array_column($active, 'id', 'url') === ['1.png' => $activeBefore['1.png'], '2.png' => $activeBefore['2.png']], 'Media replacement recreated rows that stayed listed');
$front = $imagesAfter[$activeBefore['2.png']];
checkImport($front['description'] === 'Kept description' && $front['target'] === 'https://example.invalid/kept' && $front['title'] === 'Front' && (int)$front['ordering'] === 1 && (int)$imagesAfter[$activeBefore['1.png']]['ordering'] === 2, 'Media replacement lost description, target, title or order');
checkImport(count(array_filter($imagesAfter, static fn(array $row): bool => (int)$row['deleted'] && !(int)$imagesBefore[$row['id']]['deleted'])) === 6 && is_file($images.'/8.png'), 'Unlisted media were not soft-deleted or their files were removed');
$mediaRows = $adapter->fetchAll('SELECT * FROM media ORDER BY id');
productCsv($itemDb, "sku;title;image1url;image1title;image2url\nPRODUCT;Media kept;2.png;Front;1.png\n");
checkImport($itemDb->getItem(50)['title'] === 'Media kept' && $adapter->fetchAll('SELECT * FROM media ORDER BY id') === $mediaRows, 'Updating an item rewrote its unchanged media');
$writes = $adapter->writes;
checkImport(productCsv($itemDb, $kept)['unchanged'] === 1 && $adapter->writes === $writes, 'Identical media re-import wrote data');
productCsv($itemDb, "sku;title\nPRODUCT;Changed\n");
productCsv($itemDb, $eight);
productCsv($itemDb, "sku;media1url;media1title\nPRODUCT;manual.pdf;#sku# manual\n");
checkImport(count($mediaDb->getMediaByContext('items', 'item', 50, 'image')) === 8 && $mediaDb->getMediaByContext('items', 'item', 50, 'download')[0]['title'] === 'PRODUCT manual', 'Downloads changed images or placeholders');
foreach(["sku;image1url\nPRODUCT;missing.png\n", "sku;image1url\nPRODUCT;../downloads/manual.pdf\n", "sku;image1title\nPRODUCT;orphan\n", "sku;image1url;image2url\nPRODUCT;1.png;1.png\n"] as $csv) invalidProduct($itemDb, $csv, 'invalid image list');
symlink($downloads.'/manual.pdf', $images.'/escape.png');
invalidProduct($itemDb, "sku;image1url\nPRODUCT;escape.png\n", 'media symlink escape');
// The failing list reorders the stored rows; the failure hits the second update after the first one was written.
productFailure($itemDb, str_replace(';1.png;2.png;', ';2.png;1.png;', $eight), "CREATE TRIGGER product_import_failure BEFORE UPDATE ON media FOR EACH ROW BEGIN IF NEW.url = '1.png' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'media failure'; END IF; END");
productCsv($itemDb, "sku;image1url\nPRODUCT;\n");
checkImport(count($mediaDb->getMediaByContext('items', 'item', 50, 'image')) === 0 && count($mediaDb->getMediaByContext('items', 'item', 50, 'download')) === 1 && is_file($images.'/10.png'), 'Explicit empty image list or physical file preservation failed');
productCsv($itemDb, "sku;media1url\nPRODUCT;\n");
checkImport(count($mediaDb->getMediaByContext('items', 'item', 50)) === 0, 'Explicit empty download list failed');

// Image and download lists by mode, as the preview passes them: add keeps unlisted entries, replace makes the list exact.
function productModes(string $csv, array $modes, array $clear = []): array
{
	global $adapter, $itemDb;
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, $csv);
	rewind($stream);
	$rows = Items_Service_CsvImport::read($stream, ';', '"', ['sku']);
	fclose($stream);
	return Items_Service_CsvImport::transaction($adapter, 7, $itemDb->importTables($rows), static function() use ($adapter, $itemDb, $rows, $modes, $clear) {
		$prepared = $itemDb->prepareImport($rows, [], null, $clear, false, $modes);
		$identities = [];
		return [$prepared[0][4]['media'], $itemDb->saveImport($prepared, $rows, $identities, $modes)];
	});
}
$activeMedia = static fn(string $type): array => array_map(static fn(array $row): array => [$row['url'], $row['title'], (int)$row['ordering']], $adapter->fetchAll("SELECT url, title, ordering FROM media WHERE parentid = 50 AND clientid = 7 AND type = ? AND deleted = 0 ORDER BY ordering, id", [$type]));
$counts = static fn(int $added, int $updated, int $unchanged, int $kept, int $removed): array => ['added' => $added, 'updated' => $updated, 'unchanged' => $unchanged, 'kept' => $kept, 'removed' => $removed];
productCsv($itemDb, "sku;image1url;image1title;image2url;image3url;media1url;media1title\nPRODUCT;1.png;One;2.png;3.png;manual.pdf;Manual\n");
[$plan] = productModes("sku;image1url;image2url\nPRODUCT;2.png;4.png\n", ['images' => 'add']);
checkImport($plan === ['images' => $counts(1, 0, 1, 2, 0)] && $activeMedia('image') === [['1.png', 'One', 1], ['2.png', '', 2], ['3.png', '', 3], ['4.png', '', 4]] && $activeMedia('download') === [['manual.pdf', 'Manual', 1]], 'Adding images replaced the list, moved a kept image or did not append at the end: '.json_encode([$plan, $activeMedia('image')]));
$writes = $adapter->writes;
[$plan, $result] = productModes("sku;image1url;image1title;image2url\nPRODUCT;1.png;;4.png\n", ['images' => 'add']);
checkImport($plan === ['images' => $counts(0, 0, 2, 2, 0)] && $result['unchanged'] === 1 && $adapter->writes === $writes && $activeMedia('image')[0] === ['1.png', 'One', 1], 'An empty title cell or an identical added list changed data: '.json_encode($plan));
[$plan] = productModes("sku;image1url;image1title\nPRODUCT;1.png;\n", ['images' => 'add'], ['image1title']);
checkImport($plan === ['images' => $counts(0, 1, 0, 3, 0)] && $activeMedia('image')[0] === ['1.png', '', 1], 'A cleared title column did not clear the stored title');
[$plan] = productModes("sku;image1url;image1ordering;media1url;media1title\nPRODUCT;4.png;0;manual.pdf;Handbook\n", ['images' => 'add', 'downloads' => 'add']);
checkImport($plan === ['images' => $counts(0, 1, 0, 3, 0), 'downloads' => $counts(0, 1, 0, 0, 0)] && $activeMedia('image')[0] === ['4.png', '', 0] && $activeMedia('download') === [['manual.pdf', 'Handbook', 1]], 'An explicit order or a download title in mode add was ignored');
[$plan, $result] = productModes("sku;image1url\nPRODUCT;\n", []);
checkImport($plan === ['images' => $counts(0, 0, 0, 4, 0)] && $result['unchanged'] === 1 && count($activeMedia('image')) === 4, 'An empty image column without a mode removed images');
$adapter->insert('media', ['parentid' => 50, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => '3.png', 'ordering' => 9, 'clientid' => 7]);
$mediaBefore = count($adapter->fetchAll('SELECT id FROM media'));
[$plan] = productModes("sku;image1url;image2url\nPRODUCT;3.png;2.png\n", ['images' => 'replace']);
checkImport($plan === ['images' => $counts(0, 1, 1, 0, 3)] && $activeMedia('image') === [['3.png', '', 1], ['2.png', '', 2]] && $activeMedia('download') === [['manual.pdf', 'Handbook', 1]] && count($adapter->fetchAll('SELECT id FROM media')) === $mediaBefore && is_file($images.'/1.png') && is_file($images.'/4.png'), 'Replacing images did not hide unlisted entries and duplicates, touched downloads or deleted rows or files: '.json_encode([$plan, $activeMedia('image')]));
[$plan] = productModes("sku;media1url\nPRODUCT;\n", ['images' => 'add', 'downloads' => 'replace']);
checkImport($plan === ['downloads' => $counts(0, 0, 0, 0, 1)] && $activeMedia('download') === [] && count($activeMedia('image')) === 2, 'An empty download list in mode replace did not remove only the downloads');
productCsv($itemDb, "sku;image1url\nPRODUCT;\n");

$new = "\xEF\xBB\xBFtitle;sku;Typ;price;dewawidiscount;quantityreminder;currency;manufacturer;deliverytime;image1url;image1title;media1url\n#Typ# #sku#;NEW;Device;12,50;10;0;EUR (€);Maker;In stock;1.png;#sku# image;manual.pdf\n;;;;;;;;;;;\n";
productCsv($itemDb, $new);
$newItem = $itemDb->getItemBySKU('NEW');
checkImport($newItem['title'] === 'Device NEW' && $newItem['price'] === '11.2500' && $newItem['currency'] === 'EUR' && count($mediaDb->getMediaByContext('items', 'item', (int)$newItem['id'])) === 2, 'New item mapping, placeholders, discount or downloads failed');
productCsv($itemDb, $new);
checkImport($itemDb->getItemBySKU('NEW')['id'] === $newItem['id'], 'Reimport changed item identity');
productCsv($itemDb, "sku;price;specialprice;quantityreminder\nPRODUCT;0;0;0\n");
checkImport($itemDb->getItem(50)['price'] === '0.0000' && $itemDb->getItem(50)['specialprice'] === '0.0000', 'Zero values were skipped');
foreach([
	"title\nMissing SKU\n", "sku;title;title\nPRODUCT;a;b\n", "sku;title\nPRODUCT;a\nPRODUCT;b\n", "sku;title\nPRODUCT;a\nproduct;b\n", "sku;title\nACCENT;a\nÁCCENT;b\n", "sku;title\nPRODUCT;a\nNEW\n", "sku;title\nPRODUCT;a\n;missing\n", "sku;title\nPRODUCT;\"bad\n",
	"sku;price\nPRODUCT;1e6\n", "sku;price;dewawidiscount\nPRODUCT;12;101\n", "sku;inventory\nPRODUCT;abc\n", "sku;manufacturerid\nPRODUCT;2\n", "sku;currency\nPRODUCT;USD\n", "sku;category\nPRODUCT;Missing\n", "sku;title\nPRODUCT;invalid\xFF\n", "sku;title\nPRODUCT;".str_repeat('x', 256)."\n",
] as $csv) invalidProduct($itemDb, $csv, 'invalid item CSV');
productFailure($itemDb, "sku;title\nPRODUCT;Rollback\nNEW;Rollback\n", "CREATE TRIGGER product_import_failure BEFORE UPDATE ON item FOR EACH ROW BEGIN IF NEW.sku = 'NEW' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'second item failure'; END IF; END");

// Option replacement preserves unambiguous option and set IDs, and historical relations.
$options = "parentsku;set;sku;title;description;price;quantity;currency;dewawidiscount\nPRODUCT;Cooling;O1;First;#sku#;10;0;EUR;10\nPRODUCT;Cooling;O2;Second;description;20;1;EUR;\nPRODUCT;Other;O3;Third;description;30;1;EUR;\n";
$result = productCsv($optionDb, $options);
$current = $optionDb->getPositions(50)->toArray();
$optionIds = array_column($current, 'id', 'sku');
$setIds = array_column((new Items_Model_DbTable_Itemoptset())->getPositionSets(50)->toArray(), 'id', 'title');
checkImport($result['created'] === 3 && $current[0]['price'] === '9.0000' && $current[0]['quantity'] === '0.0000' && $current[0]['description'] === 'PRODUCT', 'Option decimals, discount or placeholders failed');
$adapter->insert('itemvariantopt', ['itemid' => (int)$newItem['id'], 'itemoptid' => $optionIds['O1'], 'clientid' => 7]);
$relations = $adapter->fetchAll('SELECT * FROM itemvariantopt');
productCsv($optionDb, $options);
checkImport($optionIds === array_column($optionDb->getPositions(50)->toArray(), 'id', 'sku') && $setIds === array_column((new Items_Model_DbTable_Itemoptset())->getPositionSets(50)->toArray(), 'id', 'title'), 'Option reimport regenerated identities');
productCsv($optionDb, "parentsku;set;sku;title;price\nPRODUCT;Cooling;O1;First updated;5\n");
checkImport(count($optionDb->getPositions(50)) === 1 && (int)$optionDb->getPositions(50)[0]['id'] === (int)$optionIds['O1'] && count((new Items_Model_DbTable_Itemoptset())->getPositionSets(50)) === 1, 'Reduced option list did not preserve identity/remove group');
checkImport($adapter->fetchAll('SELECT * FROM itemvariantopt') === $relations && (int)$adapter->fetchOne('SELECT deleted FROM itemopt WHERE id = ?', [$optionIds['O2']]) === 1, 'Removed options or variant relations lost history');
productCsv($optionDb, "parentsku;title\nUNTOUCHED;Independent\n");
$otherOptions = $optionDb->getPositions(51)->toArray();
foreach([
	"parentsku;title\nMISSING;Bad\n", "parentsku;title\nFOREIGN;Bad\n", "parentsku;title\nPRODUCT;\n", "parentsku;title\n;Bad\n", "parentsku;title\nPRODUCT;Good\nPRODUCT\n", "parentsku;title\nPRODUCT;Duplicate\nPRODUCT;Duplicate\n", "parentsku;title;price\nPRODUCT;Bad;12oops\n", "parentsku;title;currency\nPRODUCT;Bad;USD\n", "parentsku;title;manufacturerid\nPRODUCT;Bad;2\n", "parentsku;title;quantity\nPRODUCT;Bad;0.12345\n",
] as $csv) invalidProduct($optionDb, $csv, 'invalid option CSV');
productFailure($optionDb, $options, "CREATE TRIGGER product_import_failure BEFORE INSERT ON itemopt FOR EACH ROW BEGIN IF NEW.sku = 'O2' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'option failure'; END IF; END");
productFailure($optionDb, "parentsku;title;set\nPRODUCT;New;New group\n", "CREATE TRIGGER product_import_failure BEFORE INSERT ON itemoptset FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'group failure'");
productFailure($optionDb, "parentsku;title;set\nPRODUCT;Changed;New group\n", "CREATE TRIGGER product_import_failure BEFORE UPDATE ON itemopt FOR EACH ROW BEGIN IF NEW.deleted = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'removal failure'; END IF; END");
checkImport($optionDb->getPositions(51)->toArray() === $otherOptions, 'Absent item options changed');
$adapter->query('ALTER TABLE itemopt ENGINE=MyISAM');
$before = productSnapshot();
try { productCsv($optionDb, $options); throw new RuntimeException('Accepted MyISAM'); }
catch(RuntimeException $e) { checkImport(str_contains($e->getMessage(), 'transactional') && $before === productSnapshot(), 'Nontransactional options changed'); }
finally { $adapter->query('ALTER TABLE itemopt ENGINE=InnoDB'); }

// Existing ordinary attribute groups are retained as historical rows when replaced.
productCsv($attributeDb, "sku;title;set\nPRODUCT;One;Old group\nPRODUCT;Two;Old group\n");
$oldSet = (int)$adapter->fetchOne("SELECT id FROM itematrset WHERE parentid = 50 AND deleted = 0");
productCsv($attributeDb, "sku;title;set\nPRODUCT;One;Current group\n");
checkImport(count($attributeDb->getPositions(50)) === 1 && (int)$adapter->fetchOne('SELECT deleted FROM itematrset WHERE id = ?', [$oldSet]) === 1, 'Historical attribute group was removed or remained active');
invalidProduct($attributeDb, "sku;title;manufacturerid\nPRODUCT;Bad;2\n", 'foreign attribute manufacturer');
invalidProduct($attributeDb, "sku;title;currency\nPRODUCT;Bad;USD\n", 'unknown attribute currency');

invalidProduct($itemDb, "sku;image1url;image1title\nPRODUCT;;Incomplete\n", 'incomplete media metadata');
file_put_contents($images.'/invalid.png', 'not an image');
invalidProduct($itemDb, "sku;image1url\nPRODUCT;invalid.png\n", 'invalid image content');
productCsv($itemDb, "sku;image1url;image1ordering\nPRODUCT;1.png;\n");
checkImport((int)$mediaDb->getMediaByContext('items', 'item', 50, 'image')[0]['ordering'] === 1, 'Blank optional image ordering did not use its legacy default');
invalidProduct($optionDb, "parentsku;title;priceruleaction\nPRODUCT;Bad;unknown\n", 'invalid option price rule');
invalidProduct($attributeDb, "sku;title;priceruleaction;priceruleamount\nPRODUCT;Bad;bypercent;101\n", 'invalid attribute price rule');

productCsv($itemDb, "sku;tax\nPRODUCT;19,0\n");
checkImport((int)$itemDb->getItem(50)['taxid'] === 1, 'Legacy decimal tax rate lookup failed');

// SKU lookup follows the database collation without changing the stored identity.
productCsv($itemDb, "sku;title\nproduct;Case update\n");
checkImport($itemDb->getItem(50)['sku'] === 'PRODUCT', 'Case-insensitive SKU lookup changed its identity');
$adapter->insert('item', ['id' => 60, 'catid' => 0, 'shopid' => 0, 'sku' => 'AMBIGUOUS', 'clientid' => 7]);
$adapter->insert('item', ['id' => 61, 'catid' => 0, 'shopid' => 0, 'sku' => 'ambiguous', 'clientid' => 7]);
invalidProduct($itemDb, "sku;title\nAMBIGUOUS;Bad\n", 'ambiguous database SKU');
$adapter->update('item', ['deleted' => 1], 'id = 61');

// A unique option can move to a renamed group while keeping its ID and variant relation.
productCsv($optionDb, "parentsku;set;sku;title\nPRODUCT;Original;MOVE;Moving option\n");
$movingId = (int)$optionDb->getPositions(50)[0]['id'];
productCsv($optionDb, "parentsku;set;sku;title\nPRODUCT;Renamed;MOVE;Renamed option\n");
checkImport((int)$optionDb->getPositions(50)[0]['id'] === $movingId && $optionDb->getPositions(50)[0]['price'] === null, 'Unambiguous group move regenerated the option ID');

// Shop category paths are scoped by tenant, type and shop; public slugs retain their value.
$adapter->insert('shop', ['id' => 1, 'title' => 'Test shop', 'clientid' => 7]);
$adapter->insert('shop', ['id' => 2, 'title' => 'Foreign shop', 'clientid' => 8]);
$adapter->insert('category', ['id' => 100, 'parentid' => 0, 'shopid' => 1, 'type' => 'shop', 'title' => 'Catalog', 'clientid' => 7]);
$adapter->insert('category', ['id' => 101, 'parentid' => 100, 'shopid' => 1, 'type' => 'shop', 'title' => 'Devices', 'clientid' => 7]);
$adapter->insert('category', ['id' => 102, 'parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => 'Items', 'clientid' => 7]);
$slugDb = new Admin_Model_DbTable_Slug();
$slugDb->saveSlug('shops', 'category', 1, 0, 100, 'catalog');
$slugDb->saveSlug('shops', 'category', 1, 100, 101, 'devices');
$shopCsv = "sku;shopid;shopcategory;category\nPRODUCT;1;Catalog > Devices;Items\n";
productCsv($itemDb, $shopCsv);
$slugDb->saveSlug('shops', 'item', 1, 101, 50, 'established-product');
productCsv($itemDb, $shopCsv);
checkImport($slugDb->getEntitySlug('shops', 'item', 50)['slug'] === 'established-product' && (int)$itemDb->getItem(50)['catid'] === 102, 'Shop/category mapping or existing public slug changed');
productCsv($itemDb, "sku;shopid\nPRODUCT;1\n");
checkImport((int)$itemDb->getItem(50)['shopcatid'] === 101, 'Unchanged shop ID cleared an omitted category');
invalidProduct($itemDb, "sku;shopid\nPRODUCT;2\n", 'foreign shop');
invalidProduct($itemDb, "sku;catid\nPRODUCT;101\n", 'wrong category type');
invalidProduct($itemDb, "sku;shopid;shopcategory\nPRODUCT;1;Missing > Devices\n", 'invalid shop category path');
require __DIR__.'/shop-visibility-db.php';
require __DIR__.'/public-visibility-db.php';
$adapter->insert('ebayaccount', ['id' => 1, 'userid' => 'test-ebay', 'clientid' => 7]);
$adapter->insert('ebayaccount', ['id' => 2, 'userid' => 'foreign-ebay', 'clientid' => 8]);
productCsv($itemDb, "sku;ebayuserid;ebaycategory1\nPRODUCT;test-ebay;123\n");
checkImport((int)$adapter->fetchOne('SELECT accountid FROM ebaylisting WHERE itemid = 50 AND deleted = 0') === 1, 'eBay account mapping failed');
invalidProduct($itemDb, "sku;ebayuserid\nPRODUCT;foreign-ebay\n", 'foreign eBay account');
$ebayBefore = $adapter->fetchAll('SELECT * FROM ebaylisting ORDER BY id');
productCsv($itemDb, "sku;ebayuserid\nPRODUCT;\n");
checkImport($adapter->fetchAll('SELECT * FROM ebaylisting ORDER BY id') === $ebayBefore, 'Blank optional eBay account changed an existing listing');
// The stored list holds only 1.png, so 2.png has to be inserted after the shop and eBay changes.
productFailure($itemDb, "sku;shopid;shopcatid;image1url;ebayuserid\nPRODUCT;1;100;2.png;0\n", "CREATE TRIGGER product_import_failure BEFORE INSERT ON media FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'combined media failure'");
checkImport((int)$adapter->fetchOne('SELECT COUNT(*) FROM ebaylisting WHERE itemid = 50 AND deleted = 0') === 0, 'Explicit eBay removal failed');
productFailure($itemDb, "sku;shopid;shopcatid\nFAIL-SLUG;1;101\n", "CREATE TRIGGER product_import_failure BEFORE INSERT ON slug FOR EACH ROW BEGIN IF NEW.controller = 'item' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'slug failure'; END IF; END");

// Independent processes serialize across item/attribute/option imports; killed imports roll back.
function startProductWorker(string $mode): array
{
	global $socket;
	$process = proc_open([PHP_BINARY, __DIR__.'/fixtures/product-import-worker.php', $socket, $mode], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	if(!is_resource($process)) throw new RuntimeException('Product worker failed to start');
	stream_set_timeout($pipes[1], 15);
	checkImport(trim((string)fgets($pipes[1])) === 'START', 'Product worker did not start');
	return [$process, $pipes];
}
$before = productSnapshot();
$workerA = startProductWorker('pause');
checkImport(trim((string)fgets($workerA[1][1])) === 'PAUSED', 'Option writer did not pause');
$workerB = startProductWorker('item');
$readPipes = [$workerB[1][1]]; $writePipes = $exceptPipes = [];
checkImport(stream_select($readPipes, $writePipes, $exceptPipes, 0, 300000) === 0 && proc_get_status($workerB[0])['running'], 'Item import bypassed option lock');
checkImport(productSnapshot() === $before, 'Reader saw uncommitted options or groups');
fwrite($workerA[1][0], "continue\n");
finishImportWorker($workerA);
finishImportWorker($workerB);
checkImport(count($optionDb->getPositions(50)) === 1 && $itemDb->getItem(50)['title'] === 'Serialized', 'Concurrent committed state is incomplete');
$before = productSnapshot();
$workerA = startProductWorker('pause');
checkImport(trim((string)fgets($workerA[1][1])) === 'PAUSED', 'Abort writer did not pause');
proc_terminate($workerA[0], 9);
foreach($workerA[1] as $pipe) fclose($pipe);
proc_close($workerA[0]);
$lock = Items_Service_CsvImport::lockName($adapter, 7);
checkImport((int)$adapter->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) === 1 && productSnapshot() === $before, 'Killed import left partial writes or retained its lock');
$adapter->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
$workerB = startProductWorker('replace');
finishImportWorker($workerB);
checkImport(count($optionDb->getPositions(50)) === 1 && $optionDb->getPositions(50)[0]['title'] === 'Concurrent', 'Retry after process abort failed');

// A held import lock times out before a transaction or any write begins.
$lockHolder = importAdapter($socket);
$lock = Items_Service_CsvImport::lockName($adapter, 7);
checkImport((int)$lockHolder->fetchOne('SELECT GET_LOCK(?, 1)', [$lock]) === 1, 'Could not hold test import lock');
$before = productSnapshot(); $writes = $adapter->writes;
try {
	productCsv($optionDb, "parentsku;title\nPRODUCT;Blocked\n");
	throw new RuntimeException('Import bypassed lock timeout');
} catch(RuntimeException $e) {
	checkImport(str_contains($e->getMessage(), 'Another product import') && $before === productSnapshot() && $writes === $adapter->writes && !$adapter->getConnection()->inTransaction(), 'Lock timeout changed data or left a transaction');
} finally { $lockHolder->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]); }
invalidProduct($optionDb, "parentsku;title\nPRODUCT;Valid\nMISSING;Bad\n", 'late missing parent SKU');
productFailure($optionDb, "parentsku;title;set\nPRODUCT;First parent;Multi\nNEW;Second parent;Multi\n", "CREATE TRIGGER product_import_failure BEFORE INSERT ON itemoptset FOR EACH ROW BEGIN IF NEW.parentid = ".(int)$newItem['id']." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'second parent failure'; END IF; END");
// Ownership and history columns are ignored; a wrong id is no longer ignored but rejects the file.
invalidProduct($itemDb, "sku;id;clientid;parentid;deleted;createdby\nPRODUCT;999;8;11;1;999\n", 'protected columns with a wrong id', 'id_mismatch');
productCsv($itemDb, "sku;id;clientid;parentid;deleted;createdby\nPRODUCT;50;8;11;1;999\n");
checkImport((int)$itemDb->getItem(50)['clientid'] === 7 && $itemDb->getItem(50)['parentid'] === null && (int)$itemDb->getItem(50)['createdby'] !== 999, 'CSV overwrote ownership, history or variant parent');

// A nontransactional media table only blocks imports that actually replace media.
$adapter->query('ALTER TABLE media ENGINE=MyISAM');
productCsv($itemDb, "sku;title\nPRODUCT;No media mutation\n");
$before = productSnapshot();
try { productCsv($itemDb, "sku;image1url\nPRODUCT;1.png\n"); throw new RuntimeException('Accepted nontransactional media replacement'); }
catch(RuntimeException $e) { checkImport(str_contains($e->getMessage(), 'transactional') && $before === productSnapshot(), 'Nontransactional media replacement changed data'); }
finally { $adapter->query('ALTER TABLE media ENGINE=InnoDB'); }

require __DIR__.'/import-validation-db.php';

// At least 12,000 rows; record reads separately to expose accidental sibling normalization/N+1.
require __DIR__.'/item-master-data-db.php';
// An imported status change of an existing item is logged in the import transaction; nothing else writes the history.
$statusLog = static fn(): array => $adapter->fetchAll('SELECT clientid, itemid, previous, lifecycle, source, createdby FROM itemlifecyclelog ORDER BY id');
checkImport(in_array('itemlifecyclelog', $itemDb->importTables([['sku' => 'PRODUCT', 'lifecycle' => 'archived', '_line' => 2]]), true) && !in_array('itemlifecyclelog', $itemDb->importTables([['sku' => 'PRODUCT', 'title' => 'x', '_line' => 2]]), true), 'Status history is not part of status imports only');
productCsv($itemDb, "sku;lifecycle\nPRODUCT;phasing_out\nUNTOUCHED;active\n");
checkImport($statusLog() === [['clientid' => '7', 'itemid' => '50', 'previous' => 'active', 'lifecycle' => 'phasing_out', 'source' => 'import', 'createdby' => '11']], 'Imported status change was not logged once: '.json_encode($statusLog()));
$writes = $adapter->writes;
checkImport(productCsv($itemDb, "sku;lifecycle\nPRODUCT;phasing_out\n")['unchanged'] === 1 && $adapter->writes === $writes && count($statusLog()) === 1, 'Unchanged imported status wrote the item or its history');
productCsv($itemDb, "sku;title;lifecycle\nNEW-LIFECYCLE;New;in_development\n");
checkImport($adapter->fetchOne("SELECT lifecycle FROM item WHERE sku = 'NEW-LIFECYCLE' AND clientid = 7") === 'in_development' && count($statusLog()) === 1, 'A new item logged a status change or lost its status');
// A rejected row or a failure later in the file leaves status and history untouched.
invalidProduct($itemDb, "sku;lifecycle\nPRODUCT;discontinued\nUNTOUCHED;retired\n", 'status file with an invalid row', 'lifecycle_invalid');
$adapter->query("CREATE TRIGGER product_import_failure BEFORE UPDATE ON item FOR EACH ROW BEGIN IF NEW.sku = 'UNTOUCHED' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'status failure'; END IF; END");
try { productCsv($itemDb, "sku;lifecycle\nPRODUCT;discontinued\nUNTOUCHED;archived\n"); throw new RuntimeException('Injected status failure did not run'); }
catch(Zend_Db_Exception $e) { checkImport($adapter->fetchOne('SELECT lifecycle FROM item WHERE id = 50') === 'phasing_out' && count($statusLog()) === 1 && !$adapter->getConnection()->inTransaction(), 'Failed status import kept its history or status'); }
finally { $adapter->query('DROP TRIGGER product_import_failure'); }
$adapter->query("CREATE TRIGGER product_import_failure BEFORE INSERT ON itemlifecyclelog FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'history failure'; END");
try { productCsv($itemDb, "sku;lifecycle\nPRODUCT;discontinued\n"); throw new RuntimeException('Injected history failure did not run'); }
catch(Zend_Db_Exception $e) { checkImport($adapter->fetchOne('SELECT lifecycle FROM item WHERE id = 50') === 'phasing_out' && count($statusLog()) === 1, 'Status changed without its history'); }
finally { $adapter->query('DROP TRIGGER product_import_failure'); }
// Foreign, child-tenant and deleted items are never changed or logged; each tenant logs only its own items.
foreach([[8, 'PRODUCT'], [9, 'PRODUCT'], [7, 'DELETED-ID']] as [$tenant, $sku]) invalidProduct((new Items_Model_DbTable_Item())->setClientId($tenant), "sku;lifecycle\n$sku;archived\n", "status of $sku in tenant $tenant", 'item_missing', true);
invalidProduct($itemDb, "sku;id;lifecycle\nPRODUCT;52;archived\n", 'status with a foreign item id', 'id_mismatch');
productCsv((new Items_Model_DbTable_Item())->setClientId(8), "sku;lifecycle\nFOREIGN-ID;discontinued\n");
checkImport($statusLog()[1] === ['clientid' => '8', 'itemid' => '52', 'previous' => 'active', 'lifecycle' => 'discontinued', 'source' => 'import', 'createdby' => '11'] && count($statusLog()) === 2
	&& $adapter->fetchOne('SELECT lifecycle FROM item WHERE id = 53') === 'active' && $adapter->fetchOne('SELECT lifecycle FROM item WHERE id = 50') === 'phasing_out', 'Status history crossed tenants: '.json_encode($statusLog()));
$adapter->query("DELETE FROM item WHERE sku = 'NEW-LIFECYCLE'");
$adapter->update('item', ['lifecycle' => 'active'], ['id IN (?)' => [50, 52]]);
$adapter->query('DELETE FROM itemlifecyclelog');
// The status is independent of stock: an item with stock is archived and one without stays active, both as the file
// says; stock is neither read for it nor booked (rows set up outside the write log of this test).
$adapter->getConnection()->exec('INSERT INTO itemstock (itemid, warehouseid, quantity, clientid) VALUES (50, 1, 5, 7)');
$stockRows = $adapter->fetchAll('SELECT * FROM itemstock ORDER BY id');
productCsv($itemDb, "sku;lifecycle\nPRODUCT;archived\nUNTOUCHED;active\n");
checkImport($adapter->fetchPairs("SELECT sku, lifecycle FROM item WHERE id IN (50, 51) ORDER BY id") === ['PRODUCT' => 'archived', 'UNTOUCHED' => 'active'] && $adapter->fetchAll('SELECT * FROM itemstock ORDER BY id') === $stockRows, 'Imported status depends on stock or changed it');
$adapter->getConnection()->exec('DELETE FROM itemstock WHERE itemid = 50 AND clientid = 7');
$adapter->update('item', ['lifecycle' => 'active'], ['id = ?' => 50]);
$adapter->query('DELETE FROM itemlifecyclelog');

// An ended product leaving the website answers "permanently removed" at all its addresses, until it returns; an active one keeps today's 404.
$writes = $adapter->writes;
$current = $slugDb->getPathsByEntity('shops', 'item', [50, 51, 50, 0]);
checkImport(array_keys($current) === [50, 51] && preg_match('~^catalog/(devices/)?established-product$~', (string)$current[50]) && $current[51] === null && $adapter->writes === $writes, 'Current item paths were not read in bulk without writing: '.json_encode($current));
$itemPath = $current[50];
$adapter->insert('slugredirect', ['clientid' => 7, 'shopid' => 1, 'module' => 'shops', 'controller' => 'item', 'entityid' => 50, 'path' => 'older-product', 'pathhash' => hash('sha256', 'older-product')]);
$addresses = static fn(string $path): array => $adapter->fetchAll("SELECT path, status, controller, entityid, deleted FROM slugredirect WHERE clientid = 7 AND shopid = 1 AND path IN (?, 'older-product') ORDER BY path", [$path]);
$address = static fn(string $path, string $status): array => ['path' => $path, 'status' => $status, 'controller' => 'item', 'entityid' => '50', 'deleted' => '0'];
// The workbook preview names the address an import takes off the website and what it answers then, without writing; in
// a workbook the empty shop category clears the stored one only when chosen.
$addressPreview = static function(string $csv) use ($adapter): array {
	$book = Items_Service_CsvImport::workbook($csv, 'items.csv', ';', '"', 'item', [Items_Service_WorkbookImport::class, 'known']);
	$writes = $adapter->writes;
	$changes = (new Items_Service_WorkbookImport())->process($book, (new Items_Service_ExcelImport())->mapping($book), null, ['shopcatid'])['changes'];
	checkImport($adapter->writes === $writes, 'The address preview wrote data');
	return array_map(static fn(array $entry): array => [$entry['sku'], $entry['path'], $entry['address']], $changes['visibility']);
};
checkImport($addressPreview("sku;shopcatid\nPRODUCT;\n") === [['PRODUCT', $itemPath, 'removed']] && $addressPreview("sku;title\nPRODUCT;Other title\n") === [], 'Preview of an active product leaving the website: '.json_encode($addressPreview("sku;shopcatid\nPRODUCT;\n")));
productCsv($itemDb, "sku;shopcatid
PRODUCT;
");
checkImport(!$slugDb->getEntitySlug('shops', 'item', 50) && $addresses($itemPath) === [$address('older-product', 'redirect')], 'An active product leaving the website changed its addresses: '.json_encode($addresses($itemPath)));
productCsv($itemDb, "sku;shopcatid
PRODUCT;101
");
$slugDb->saveSlug('shops', 'item', 1, 101, 50, 'established-product');
$itemPath = $slugDb->getPathsByEntity('shops', 'item', [50])[50];
$adapter->query("DELETE FROM slugredirect WHERE clientid = 7 AND shopid = 1 AND entityid = 50 AND path NOT IN (?, 'older-product')", [$itemPath]);
checkImport($addressPreview("sku;lifecycle;shopcatid\nPRODUCT;archived;\n") === [['PRODUCT', $itemPath, 'gone']], 'Preview of an ended product leaving the website: '.json_encode($addressPreview("sku;lifecycle;shopcatid\nPRODUCT;archived;\n")));
productCsv($itemDb, "sku;lifecycle;shopcatid
PRODUCT;archived;
");
checkImport(!$slugDb->getEntitySlug('shops', 'item', 50) && $addresses($itemPath) === [$address($itemPath, 'gone'), $address('older-product', 'gone')], 'An ended product leaving the website did not answer 410 at its addresses: '.json_encode($addresses($itemPath)));
productCsv($itemDb, "sku;lifecycle;shopcatid
PRODUCT;active;101
");
$returned = $slugDb->getPathsByEntity('shops', 'item', [50])[50];
checkImport($returned !== null && $addresses($itemPath) === [$address($itemPath, 'redirect'), $address('older-product', 'redirect')], 'A returning product was not reached from its retired addresses: '.json_encode($addresses($itemPath)));
$slugDb->saveSlug('shops', 'item', 1, 101, 50, 'established-product');
checkImport($slugDb->getPathsByEntity('shops', 'item', [50])[50] === $itemPath, 'A returning product did not get its old address back');
$adapter->query('DELETE FROM itemlifecyclelog');

// Purchase prices change only with the right to edit them (DEEC_Permission::purchasePrices()): a changed or new purchase
// price or margin is refused with its reason, an unchanged one passes; viewing alone is not enough.
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit'], 'purchaseprice' => ['view']])], 'userid = 11');
$adapter->update('item', ['cost' => 12.5], 'id = 50');
invalidProduct($itemDb, "sku;cost\nPRODUCT;13\n", 'A changed purchase price without the edit right', 'purchase_price');
invalidProduct($itemDb, "sku;margin\nPRODUCT;3\n", 'A changed margin without the edit right', 'purchase_price');
invalidProduct($itemDb, "sku;title;cost\nNEW-EK;Neu;5\n", 'A new purchase price without the edit right', 'purchase_price');
productCsv($itemDb, "sku;subtitle;cost\nPRODUCT;Same cost;12.50\n");
checkImport($adapter->fetchOne('SELECT CONCAT_WS(",", subtitle, cost) FROM item WHERE id = 50') === 'Same cost,12.5000', 'An unchanged purchase price refused the row');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']])], 'userid = 11');
productCsv($itemDb, "sku;cost\nPRODUCT;13\n");
checkImport($adapter->fetchOne('SELECT cost FROM item WHERE id = 50') === '13.0000', 'The purchase price was not imported with the edit right');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 11');

$large = "parentsku;set;sku;title;price;quantity\n";
for($i = 1; $i <= 12000; $i++) $large .= 'PRODUCT;Group '.(int)(($i - 1) / 1000).';OPT'.$i.';Option '.$i.";12.50;1\n";
foreach(['initial', 'repeat'] as $phase) {
	$reads = $adapter->reads; $writes = $adapter->writes; $start = microtime(true);
	$result = productCsv($optionDb, $large);
	$elapsed = microtime(true) - $start;
	$readCount = $adapter->reads - $reads;
	checkImport(count($optionDb->getPositions(50)) === 12000 && $readCount < 100, 'Large option import has missing rows or N+1 reads');
	// An identical re-import keeps all option identities and writes no option again.
	if($phase === 'repeat') checkImport($result['unchanged'] === 12000 && $result['updated'] === 0 && $result['created'] === 0 && $adapter->writes - $writes === 0, 'Large reimport lost option identities or rewrote unchanged options: '.json_encode($result).' '.($adapter->writes - $writes).' writes');
	printf("LOAD %s: 12000 options, %.3fs, peak %.1f MiB, %d reads, %d writes\n", $phase, $elapsed, memory_get_peak_usage(true) / 1048576, $readCount, $adapter->writes - $writes);
}
// The special price period: dates as YYYY-MM-DD, an empty cell clears; the period of the file or, for a missing column,
// the stored one must not end before it begins.
$period = static fn(): array => $adapter->fetchRow("SELECT specialprice, COALESCE(specialpricefrom, '-') AS specialpricefrom, COALESCE(specialpriceuntil, '-') AS specialpriceuntil FROM item WHERE sku = 'SPP-1' AND clientid = 7");
productCsv($itemDb, "sku;title;price;specialprice;specialpricefrom;specialpriceuntil\nSPP-1;Period;100;80;2027-03-01;2027-03-31\n");
checkImport($period() === ['specialprice' => '80.0000', 'specialpricefrom' => '2027-03-01', 'specialpriceuntil' => '2027-03-31'], 'Special price period not imported: '.json_encode($period()));
invalidProduct($itemDb, "sku;specialpricefrom\nSPP-1;31.03.2027\n", 'Special price date in another format', 'date');
invalidProduct($itemDb, "sku;specialpriceuntil\nSPP-1;2027-02-30\n", 'Impossible special price date', 'date');
invalidProduct($itemDb, "sku;specialpriceuntil\nSPP-1;2027-02-28\n", 'Special price ending before the stored beginning', 'special_price_period');
invalidProduct($itemDb, "sku;specialpricefrom;specialpriceuntil\nSPP-1;2027-04-01;2027-03-31\n", 'Special price ending before its beginning', 'special_price_period');
checkImport($period()['specialpriceuntil'] === '2027-03-31', 'A refused special price period changed the item');
productCsv($itemDb, "sku;specialpricefrom;specialpriceuntil\nSPP-1;2027-03-15;\n");
checkImport($period() === ['specialprice' => '80.0000', 'specialpricefrom' => '2027-03-15', 'specialpriceuntil' => '-'], 'Special price period not changed or cleared: '.json_encode($period()));
// PD-02 P4: the technical product group of an item only by the path of a technical group of the tenant that is not
// deleted, never by its ID. In the preview an empty cell keeps the group unless it is cleared; the choices of attributes
// follow the group the same file assigns, also to a new item.
foreach([[9300, 0, 7, 'technical', 'Kälte', 0], [9301, 9300, 7, 'technical', 'Verdichter', 0], [9302, 0, 7, 'item', 'Nur Artikel', 0], [9303, 0, 7, 'series', 'Reihe X', 0], [9304, 0, 7, 'technical', 'Alt', 1], [9305, 0, 8, 'technical', 'Fremd', 0], [9306, 0, 7, 'technical', 'Doppelt', 0], [9307, 0, 7, 'technical', 'Doppelt', 0]] as [$id, $parent, $client, $type, $title, $deleted]) {
	$adapter->insert('category', ['id' => $id, 'parentid' => $parent, 'shopid' => 0, 'type' => $type, 'title' => $title, 'clientid' => $client, 'deleted' => $deleted]);
}
$adapter->insert('itematrtemplate', ['id' => 930, 'clientid' => 7, 'categoryid' => 9301, 'title' => 'Verdichter', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
// The group Kälte has a template without the choice: assigned in a file, it decides over the stored group's template.
$adapter->insert('itematrtemplate', ['id' => 931, 'clientid' => 7, 'categoryid' => 9300, 'title' => 'Kälte', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
$adapter->insert('itematrtemplateline', ['clientid' => 7, 'templateid' => 931, 'attrkey' => 'power', 'settitle' => 'Technik', 'title' => 'Leistung', 'datatype' => 'number', 'unitcode' => 'kW', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
$adapter->insert('itematrtemplateline', ['clientid' => 7, 'templateid' => 930, 'attrkey' => 'refrigerant', 'settitle' => 'Technik', 'title' => 'Kältemittel', 'datatype' => 'enum', 'allowed_json' => '{"r290":"R290","r744":"CO2"}', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
$last = array_map(static fn(string $table): int => (int)$adapter->fetchOne('SELECT COALESCE(MAX(id), 0) FROM '.$table), array_combine($lastTables = ['productimportitem', 'productimportlog', 'itematr', 'itematrset', 'item'], $lastTables));
$group = static fn(string $sku): ?string => $adapter->fetchOne('SELECT techgroupid FROM item WHERE clientid = 7 AND sku = ? AND deleted = 0', [$sku]) ?: null;
// The preview of a workbook with an items and an attributes sheet and, unless refused, its import with the preview's fingerprint.
$groupImport = static function(string $items, string $attributes = '', array $clear = []) use ($adapter): array {
	$book = ['sheets' => [], 'warnings' => [], 'sha256' => hash('sha256', $items.$attributes)];
	$mapping = array_fill_keys(array_keys(Items_Service_ExcelImport::REQUIRED), '');
	foreach(['item' => ['Artikel', $items], 'attribute' => ['Attribute', $attributes]] as $area => [$name, $csv]) {
		if($csv === '') continue;
		[$book['sheets'][$name]] = Items_Service_CsvImport::sheet($csv, $name, ';', '"', $area, [Items_Service_WorkbookImport::class, 'known']);
		$mapping[$area] = $name;
	}
	$book['areas'] = (new Items_Service_ExcelImport())->areas($book, Items_Service_ExcelImport::selection($mapping));
	$workbook = new Items_Service_WorkbookImport();
	$preview = $workbook->process($book, $mapping, null, $clear);
	$workbook->process($book, $mapping, $preview['fingerprint'], $clear);
	return $preview;
};
$groupRefused = static function(string $items, string $attributes, string $reason, string $case) use ($adapter, $groupImport): void {
	$before = productSnapshot(); $writes = $adapter->writes;
	try { $groupImport($items, $attributes); throw new RuntimeException($case.' accepted'); }
	catch(Items_Service_ImportValidation $e) { checkImport(in_array($reason, array_column($e->report()['errors'], 'reason'), true), $case.' did not report '.$reason.': '.json_encode($e->report()['errors'])); }
	checkImport(productSnapshot() === $before && $adapter->writes === $writes, $case.' changed data or attempted writes');
};
productCsv($itemDb, "sku;technicalgroup\nPRODUCT;Kälte > Verdichter\n");
checkImport($group('PRODUCT') === '9301', 'Technical group not set by its path: '.json_encode($group('PRODUCT')));
foreach(['Nur Artikel' => 'an item category', 'Reihe X' => 'a series', 'Alt' => 'a deleted group', 'Fremd' => 'a group of another tenant', 'Verdichter' => 'a child group without its parent', 'Kälte > Nur Artikel' => 'an item category below a group'] as $path => $case) {
	invalidProduct($itemDb, "sku;technicalgroup\nPRODUCT;$path\n", 'Technical group of '.$case, 'technicalgroup_missing');
}
invalidProduct($itemDb, "sku;technicalgroup\nPRODUCT;Doppelt\n", 'Ambiguous technical group', 'technicalgroup_ambiguous');
invalidProduct($itemDb, "sku;technicalgroup;techgroupid\nPRODUCT;Kälte;9300\n", 'Technical group beside its ID', 'duplicate_reference');
// VM-66: a name or path beside its filled ID column, as the export writes both where a name is not unique. The ID decides
// among the records of that name, also when the name alone is ambiguous; an empty ID cell resolves the name. A unique
// name of another record, ID 0 or an unknown name refuse the row, an ID of another tenant fails the reference check.
$referenceBefore = $adapter->fetchRow('SELECT manufacturerid, taxid, catid FROM item WHERE id = 50');
$adapter->insert('manufacturer', ['id' => 66, 'name' => 'Maker', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 67, 'name' => 'Single', 'clientid' => 7]);
$adapter->insert('taxrate', ['id' => 66, 'name' => 'VAT again', 'rate' => 19, 'clientid' => 7]);
$adapter->insert('taxrate', ['id' => 68, 'name' => 'Reduced', 'rate' => 7, 'clientid' => 7]);
foreach([[9661, 'VM66 Doppelt'], [9662, 'VM66 Doppelt'], [9663, 'VM66 Andere']] as [$id, $title]) $adapter->insert('category', ['id' => $id, 'parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => $title, 'clientid' => 7]);
$referenced = static fn(): array => array_map('intval', array_values($adapter->fetchRow('SELECT manufacturerid, taxid, catid FROM item WHERE id = 50')));
foreach(["sku;manufacturer;manufacturerid;tax;taxid;category;catid\nPRODUCT;Maker;66;19;66;VM66 Doppelt;9662\n" => [66, 66, 9662],
	"sku;manufacturer;manufacturerid;tax;taxid;category;catid\nPRODUCT;Maker;1;19;1;VM66 Doppelt;9661\n" => [1, 1, 9661],
	"sku;manufacturer;manufacturerid;category;catid\nPRODUCT;Single;67;VM66 Andere;9663\n" => [67, 1, 9663],
	"sku;manufacturer;manufacturerid;category;catid\nPRODUCT;Single;;VM66 Andere;\n" => [67, 1, 9663],
	"sku;manufacturer;manufacturerid;category;catid\nPRODUCT;Maker;066;VM66 Doppelt;+9662\n" => [66, 1, 9662]] as $csv => $expected) {
	productCsv($itemDb, $csv);
	checkImport($referenced() === $expected, 'VM-66 name beside its ID not resolved: '.json_encode([$csv, $referenced()]));
}
foreach(["sku;manufacturer;manufacturerid\nPRODUCT;Single;1\n" => ['a unique name beside the ID of another manufacturer', 'reference_conflict'],
	"sku;manufacturer;manufacturerid\nPRODUCT;Maker;0\n" => ['an ambiguous name beside ID 0', 'reference_conflict'],
	"sku;manufacturer;manufacturerid\nPRODUCT;Maker;67\n" => ['an ambiguous name beside an ID of another name', 'reference_conflict'],
	"sku;manufacturer;manufacturerid\nPRODUCT;Single;01\n" => ['a unique name beside the ID of another manufacturer with a leading zero', 'reference_conflict'],
	"sku;manufacturer;manufacturerid\nPRODUCT;Maker;-0\n" => ['an ambiguous name beside a signed zero', 'reference_conflict'],
	"sku;category;catid\nPRODUCT;VM66 Doppelt;09663\n" => ['a path beside the ID of another category with a leading zero', 'reference_conflict'],
	"sku;tax;taxid\nPRODUCT;19;68\n" => ['a tax rate beside the ID of another rate', 'reference_conflict'],
	"sku;category;catid\nPRODUCT;VM66 Doppelt;9663\n" => ['a path beside the ID of another category', 'reference_conflict'],
	"sku;manufacturer\nPRODUCT;Maker\n" => ['an ambiguous name without its ID', 'reference_ambiguous'],
	"sku;category\nPRODUCT;VM66 Doppelt\n" => ['an ambiguous path without its ID', 'category_ambiguous'],
	"sku;manufacturer;manufacturerid\nPRODUCT;Nobody;1\n" => ['an unknown name beside an ID', 'reference_missing'],
	"sku;manufacturer;manufacturerid\nPRODUCT;Maker;2\n" => ['a name beside the ID of a manufacturer of another tenant', 'reference_invalid']] as $csv => [$case, $reason])
	invalidProduct($itemDb, $csv, 'VM-66 '.$case, $reason);
// VM-55: attributes and options name their manufacturer like the items sheet. A unique name is stored as its ID, also
// for an attribute without key; an empty name clears it; an ambiguous name needs its ID beside it. A name of another
// tenant, of a deleted manufacturer or an unknown one is missing, a unique name beside another ID conflicts.
$adapter->insert('item', ['id' => 9550, 'catid' => 0, 'shopid' => 0, 'sku' => 'VM55', 'title' => 'VM-55', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 68, 'name' => 'Gone', 'clientid' => 7, 'deleted' => 1]);
$maker = static fn(string $table): array => array_map(static fn($id) => $id === null ? null : (int)$id, $adapter->fetchCol('SELECT manufacturerid FROM '.$table.' WHERE parentid = 9550 AND deleted = 0 ORDER BY id'));
foreach([[$attributeDb, 'itematr', "sku;title;value;manufacturer\nVM55;Leistung;5;Single\n", [67]], [$attributeDb, 'itematr', "sku;title;value;manufacturer;manufacturerid\nVM55;Leistung;5;Maker;66\n", [66]],
	[$attributeDb, 'itematr', "sku;title;value;manufacturer;manufacturerid\nVM55;Leistung;5;;67\n", [67]], [$attributeDb, 'itematr', "sku;title;value;manufacturer\nVM55;Leistung;5;\n", [null]],
	[$optionDb, 'itemopt', "parentsku;title;manufacturer\nVM55;Option;Single\n", [67]], [$optionDb, 'itemopt', "parentsku;title;manufacturer;manufacturerid\nVM55;Option;Maker;1\n", [1]]] as [$model, $table, $csv, $expected]) {
	productCsv($model, $csv);
	checkImport($maker($table) === $expected, 'VM-55 manufacturer name not stored: '.json_encode([$csv, $maker($table)]));
}
foreach([[$attributeDb, "sku;title;manufacturer\nVM55;Leistung;Maker\n", 'reference_ambiguous'], [$attributeDb, "sku;title;manufacturer\nVM55;Leistung;Other\n", 'reference_missing'],
	[$attributeDb, "sku;title;manufacturer\nVM55;Leistung;Gone\n", 'reference_missing'], [$attributeDb, "sku;title;manufacturer;manufacturerid\nVM55;Leistung;Single;1\n", 'reference_conflict'], [$attributeDb, "sku;title;manufacturer;manufacturerid\nVM55;Leistung;Single;01\n", 'reference_conflict'],
	[$attributeDb, "sku;title;manufacturer;manufacturerid\nVM55;Leistung;Maker;2\n", 'reference_missing'], [$optionDb, "parentsku;title;manufacturer\nVM55;Option;Maker\n", 'reference_ambiguous'],
	[$optionDb, "parentsku;title;manufacturer\nVM55;Option;Other\n", 'reference_missing'], [$optionDb, "parentsku;title;manufacturer;manufacturerid\nVM55;Option;Single;66\n", 'reference_conflict']] as [$model, $csv, $reason])
	invalidProduct($model, $csv, 'VM-55 '.json_encode($csv), $reason);
foreach(['itematr', 'itemopt', 'itematrset', 'itemoptset'] as $table) $adapter->delete($table, ['parentid = 9550']);
$adapter->delete('item', ['id = 9550']);
$adapter->delete('manufacturer', ['id = 68']);
$adapter->update('item', $referenceBefore, ['id = ?' => 50]);
$adapter->delete('manufacturer', ['id IN (66, 67)']);
$adapter->delete('taxrate', ['id IN (66, 68)']);
$adapter->delete('category', ['id IN (9661, 9662, 9663)']);
checkImport($adapter->fetchRow('SELECT manufacturerid, taxid, catid FROM item WHERE id = 50') == $referenceBefore, 'VM-66 cases left the references changed');
// The stored ID is no import column: a file with it alone changes nothing.
productCsv($itemDb, "sku;techgroupid\nPRODUCT;9305\n");
checkImport($group('PRODUCT') === '9301', 'A raw technical group ID was imported');
// The preview keeps the group for an empty cell and clears it only when chosen; a new item takes its group.
$groupImport("sku;title;technicalgroup\nPRODUCT;Established product;\n");
checkImport($group('PRODUCT') === '9301', 'An empty technical group cell cleared the group without the choice');
$groupImport("sku;technicalgroup\nPRODUCT;\n", '', ['techgroupid']);
checkImport($group('PRODUCT') === null, 'A chosen empty technical group did not clear the group');
$groupImport("sku;title;technicalgroup\nTG-NEW;Neuer Verdichter;Kälte > Verdichter\n", "sku;set;title;value;attrkey;datatype\nTG-NEW;Technik;Kältemittel;r290;refrigerant;enum\n");
$choice = static fn(string $sku): ?string => $adapter->fetchOne("SELECT a.value FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid WHERE i.sku = ? AND i.clientid = 7 AND a.attrkey = 'refrigerant' AND a.deleted = 0", [$sku]) ?: null;
checkImport($group('TG-NEW') === '9301' && $choice('TG-NEW') === 'r290', 'A new item did not take its group and the choice of its template: '.json_encode([$group('TG-NEW'), $choice('TG-NEW')]));
// A stored item without a group gets the group and a choice of its template in the same file.
$groupImport("sku;technicalgroup\nPRODUCT;Kälte > Verdichter\n", "sku;set;title;value;attrkey;datatype\nPRODUCT;Technik;Kältemittel;r744;refrigerant;enum\n");
checkImport($group('PRODUCT') === '9301' && $choice('PRODUCT') === 'r744', 'A group and a choice in the same file were not imported: '.json_encode([$group('PRODUCT'), $choice('PRODUCT')]));
$groupRefused("sku;title;technicalgroup\nTG-NEW2;Neu;Kälte > Verdichter\n", "sku;set;title;value;attrkey;datatype\nTG-NEW2;Technik;Kältemittel;r404a;refrigerant;enum\n", 'attribute_choice', 'A code outside the template');
$groupRefused("sku;title;technicalgroup\nTG-NEW2;Neu;Kälte\n", "sku;set;title;value;attrkey;datatype\nTG-NEW2;Technik;Kältemittel;r290;refrigerant;enum\n", 'attribute_choice_without_template', 'A choice in a group without it');
$groupRefused("sku;technicalgroup\nPRODUCT;Kälte\n", "sku;set;title;value;attrkey;datatype\nPRODUCT;Technik;Kältemittel;r290;refrigerant;enum\n", 'attribute_choice_without_template', 'A choice the group of the file lacks while the stored group has it');
$groupRefused("sku;title\nTG-NEW2;Neu\n", "sku;set;title;value;attrkey;datatype\nTG-NEW2;Technik;Kältemittel;r290;refrigerant;enum\n", 'attribute_choice_without_template', 'A choice of a new item without a group');
$groupRefused("sku;technicalgroup\nPRODUCT;Alt\n", "sku;set;title;value;attrkey;datatype\nPRODUCT;Technik;Kältemittel;r290;refrigerant;enum\n", 'technicalgroup_missing', 'A deleted group in the workbook');
// A new item takes the defaults of its empty number cells, in a workbook as in a CSV file; a stored item keeps its values
// for empty workbook cells, and a CSV file still refuses them for it.
$numbers = 'shopenabled;albiseligible;ebayenabled;amazonenabled;deliverytime;deliverytimeoos';
$numbered = static fn(string $sku): ?array => $adapter->fetchRow('SELECT shopenabled, albiseligible, ebayenabled, amazonenabled, deliverytime, deliverytimeoos, lifecycle FROM item WHERE clientid = 7 AND sku = ? AND deleted = 0', [$sku]) ?: null;
$defaults = ['shopenabled' => '0', 'albiseligible' => '0', 'ebayenabled' => '0', 'amazonenabled' => '0', 'deliverytime' => '0', 'deliverytimeoos' => '0', 'lifecycle' => 'in_development'];
$groupImport("sku;title;lifecycle;$numbers\nDEF-WB;Neu im Workbook;in_development;;;;;;\n");
checkImport($numbered('DEF-WB') === $defaults, 'A new workbook item did not take the defaults of its empty number cells: '.json_encode($numbered('DEF-WB')));
productCsv($itemDb, "sku;title;lifecycle;$numbers\nDEF-CSV;Neu als CSV;in_development;;;;;;\n");
checkImport($numbered('DEF-CSV') === $defaults, 'A new CSV item did not take the defaults of its empty number cells: '.json_encode($numbered('DEF-CSV')));
$adapter->update('item', ['albiseligible' => 1, 'deliverytime' => 1, 'deliverytimeoos' => 1], "clientid = 7 AND sku = 'DEF-WB'");
$groupImport("sku;title;$numbers\nDEF-WB;Neu im Workbook;;;;;;\n");
checkImport(array_intersect_key($numbered('DEF-WB'), array_flip(['albiseligible', 'deliverytime', 'deliverytimeoos'])) === ['albiseligible' => '1', 'deliverytime' => '1', 'deliverytimeoos' => '1'], 'Empty number cells changed a stored item: '.json_encode($numbered('DEF-WB')));
invalidProduct($itemDb, "sku;deliverytime\nDEF-WB;\n", 'An empty number cell of a stored CSV item', 'integer');
$adapter->update('item', ['techgroupid' => null], 'clientid = 7');
foreach($last as $table => $id) $adapter->delete($table, ['id > ?' => $id]);
$adapter->delete('itematrtemplateline');
$adapter->delete('itematrtemplate');
$adapter->delete('category', 'id BETWEEN 9300 AND 9307');

checkImport($adapter->fetchAll('SELECT * FROM salesorderpos') === $history && $adapter->fetchRow('SELECT * FROM item WHERE id = 51') === $untouched, 'Document history or absent item changed');
checkImport($adapter->fetchAll('SELECT url, title, ordering, deleted FROM media WHERE clientid = 8') === [['url' => '2.png', 'title' => 'Fremd', 'ordering' => '9', 'deleted' => '0']], 'Foreign media changed');
checkImport($adapter->stockWrites === [], 'A product import wrote stock: ' . json_encode($adapter->stockWrites));
echo "PASS: $checks product CSV validation, replacement, rollback, identity and load checks (+ $attributeChecks attribute checks)\n";
