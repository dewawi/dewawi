<?php

// Included by product-import-db.php on its disposable database only: product status, brand and series.
if(!isset($socket) || !str_starts_with($socket, '/tmp/dewawi-attribute-import-db-')) throw new RuntimeException('Isolated import socket required');
foreach(['brand', 'itemlifecyclelog', 'itemstock', 'itemalias'] as $table) {
	if(!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`'.$table.'` \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8(?:mb4)?;/s', $schema, $match)) throw new RuntimeException('Missing schema for '.$table);
	$adapter->query($match[0]);
}
checkImport($adapter->fetchOne("SELECT lifecycle FROM item WHERE id = 51") === 'active' && $adapter->fetchOne('SELECT brandid FROM item WHERE id = 51') === null, 'Existing items do not start as active without brand');
$adapter->insert('brand', ['id' => 1, 'name' => 'Own brand', 'clientid' => 7]);
$adapter->insert('brand', ['id' => 2, 'name' => 'Foreign brand', 'clientid' => 8]);
$adapter->insert('brand', ['id' => 3, 'name' => 'Removed brand', 'clientid' => 7, 'deleted' => 1]);
$adapter->insert('category', ['id' => 301, 'parentid' => 0, 'shopid' => 0, 'type' => 'series', 'title' => 'Series A', 'activated' => 1, 'clientid' => 7]);
$adapter->insert('category', ['id' => 302, 'parentid' => 0, 'shopid' => 0, 'type' => 'series', 'title' => 'Foreign series', 'clientid' => 8]);
$adapter->insert('category', ['id' => 303, 'parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => 'Not a series', 'clientid' => 7]);
$adapter->insert('category', ['id' => 304, 'parentid' => 0, 'shopid' => 0, 'type' => 'series', 'title' => 'Removed series', 'activated' => 1, 'deleted' => 1, 'clientid' => 7]);

// Import accepts only the listed status codes; an empty cell gives a new item the default, never an existing one.
invalidProduct($itemDb, "sku;title;lifecycle\nNEW-STATUS;New;retired\n", 'unknown status of a new item', 'lifecycle_invalid');
invalidProduct($itemDb, "sku;lifecycle\nPRODUCT;\n", 'empty status of an existing item', 'lifecycle_invalid');
invalidProduct($itemDb, "sku;lifecycle\nPRODUCT;Archived\n", 'status in other spelling', 'lifecycle_invalid');
productCsv($itemDb, "sku;title;lifecycle\nNEW-STATUS;New;\n");
checkImport($adapter->fetchOne("SELECT lifecycle FROM item WHERE sku = 'NEW-STATUS' AND clientid = 7") === 'active', 'Empty status of a new item is not active');
productCsv($itemDb, "sku;lifecycle;discontinuedate\nPRODUCT;phasing_out;2027-06-30\n");
checkImport($adapter->fetchRow('SELECT lifecycle, discontinuedate FROM item WHERE id = 50') === ['lifecycle' => 'phasing_out', 'discontinuedate' => '2027-06-30'], 'Imported status or end date missing');
foreach(['30.06.2027', '2027-02-30', '2027-6-3', 'soon'] as $date) invalidProduct($itemDb, "sku;discontinuedate\nPRODUCT;$date\n", 'end date '.$date, 'date');
productCsv($itemDb, "sku;discontinuedate\nPRODUCT;\n");
checkImport($adapter->fetchOne('SELECT discontinuedate FROM item WHERE id = 50') === null, 'Empty end date was not cleared');

// Brand and series references stay inside the tenant and the series category type.
foreach([['brandid', 2], ['brandid', 3], ['brandid', 99], ['seriesid', 302], ['seriesid', 303], ['seriesid', 304]] as [$field, $id]) invalidProduct($itemDb, "sku;$field\nPRODUCT;$id\n", "$field $id", 'reference_invalid');
productCsv($itemDb, "sku;brandid;seriesid\nPRODUCT;1;301\n");
checkImport($adapter->fetchRow('SELECT brandid, seriesid FROM item WHERE id = 50') === ['brandid' => '1', 'seriesid' => '301'], 'Own brand or series was not assigned');
checkImport($itemDb->isAssigned('brandid', 1, 7) && !$itemDb->isAssigned('brandid', 1, 8) && $itemDb->isAssigned('seriesid', 301, 7), 'Brand or series assignment is not found within its tenant');
$brandDb = new Admin_Model_DbTable_Brand();
checkImport(!$brandDb->canDelete(['id' => 1, 'clientid' => 7]) && $brandDb->getDeleteBlockReason(['id' => 1, 'clientid' => 7]) === 'ADMIN_BRAND_IN_USE' && $brandDb->canDelete(['id' => 2, 'clientid' => 8]), 'A brand in use can be deleted or an unused one cannot');
productCsv($itemDb, "sku;brandid;seriesid\nPRODUCT;0;\n");
checkImport($adapter->fetchRow('SELECT brandid, seriesid FROM item WHERE id = 50') === ['brandid' => null, 'seriesid' => null], 'No brand or series is not stored as NULL');
try { $itemDb->isAssigned('catid', 1, 7); checkImport(false, 'Assignment check accepted another column'); } catch(InvalidArgumentException $e) { checkImport(true, ''); }

// The status history keeps each change of the tenant; an unchanged status writes nothing.
$adapter->query('DELETE FROM itemlifecyclelog');
$logDb = (new Items_Model_DbTable_Item())->setClientId(7);
$logDb->logLifecycle([[50, 'active', 'phasing_out'], [50, 'phasing_out', 'phasing_out'], [51, 'active', 'archived']], 'import');
$log = $adapter->fetchAll('SELECT clientid, itemid, previous, lifecycle, source, createdby FROM itemlifecyclelog ORDER BY id');
checkImport($log === [['clientid' => '7', 'itemid' => '50', 'previous' => 'active', 'lifecycle' => 'phasing_out', 'source' => 'import', 'createdby' => '11'],
	['clientid' => '7', 'itemid' => '51', 'previous' => 'active', 'lifecycle' => 'archived', 'source' => 'import', 'createdby' => '11']], 'Status history is incomplete or not scoped: '.json_encode($log));
checkImport($adapter->fetchOne('SELECT lifecycle FROM item WHERE id = 51') === 'active', 'Writing the status history changed an item');
try { $logDb->logLifecycle([[50, 'active', 'archived']], 'cron'); checkImport(false, 'Unknown status history source accepted'); } catch(InvalidArgumentException $e) { checkImport(true, ''); }
$adapter->query('DELETE FROM itemlifecyclelog');

// The item list leaves archived items out of the current range, a search term still finds them.
$adapter->insert('item', ['id' => 9060, 'catid' => 0, 'shopid' => 0, 'sku' => 'RANGE-ARCHIVED', 'title' => 'Range archived', 'lifecycle' => 'archived', 'clientid' => 7]);
$adapter->insert('item', ['id' => 9061, 'catid' => 0, 'shopid' => 0, 'sku' => 'RANGE-ACTIVE', 'title' => 'Range active', 'clientid' => 7]);
$adapter->insert('item', ['id' => 9062, 'catid' => 0, 'shopid' => 0, 'sku' => 'RANGE-FOREIGN', 'title' => 'Range foreign', 'lifecycle' => 'archived', 'clientid' => 8]);
$adapter->update('item', ['brandid' => 1, 'seriesid' => 301], ['id = ?' => 9061]);
$listed = static function(array $params): array {
	$query = new DEEC_List_Query();
	[$items] = $query->fetch($params + ['limit' => 100], [], Items_Model_Entity_Item::listConfig());
	$ids = []; foreach($items as $item) if(in_array((int)$item->id, [9060, 9061, 9062], true)) $ids[] = (int)$item->id;
	sort($ids);
	return $ids;
};
checkImport($listed(['lifecycle' => 'current']) === [9061], 'Current range shows archived or foreign items');
checkImport($listed(['lifecycle' => 'current', 'keyword' => 'RANGE-ARCHIVED']) === [9060], 'Search does not find an archived item');
checkImport($listed(['lifecycle' => 'all']) === [9060, 9061] && $listed(['lifecycle' => 'archived']) === [9060] && $listed(['lifecycle' => 'invalid']) === [], 'Status filter is wrong');
checkImport($listed(['lifecycle' => 'all', 'brandid' => '1']) === [9061], 'Brand filter is wrong: '.json_encode($listed(['lifecycle' => 'all', 'brandid' => '1'])));
checkImport($listed(['lifecycle' => 'all', 'seriesid' => '301']) === [9061], 'Series filter is wrong: '.json_encode($listed(['lifecycle' => 'all', 'seriesid' => '301'])));
checkImport($listed(['lifecycle' => 'all', 'seriesid' => '302']) === [9060, 9061], 'Foreign series filter is wrong: '.json_encode($listed(['lifecycle' => 'all', 'seriesid' => '302'])));
// Document item selection lists the current range first and still offers archived items.
$suggested = array_map(static fn($item) => (int)$item['id'], $itemDb->suggestItems('Range', 7));
checkImport($suggested === [9061, 9060], 'Item selection does not put the current range first: '.json_encode($suggested));
$adapter->query('DELETE FROM item WHERE id IN (9060, 9061, 9062)');
$adapter->update('item', ['lifecycle' => 'active'], ['id = ?' => 50]);
$adapter->query("DELETE FROM item WHERE sku = 'NEW-STATUS'");
