<?php

// Included by product-import-db.php on its disposable database only.
if(!isset($socket) || !str_starts_with($socket, '/tmp/dewawi-attribute-import-db-')) throw new RuntimeException('Isolated import socket required');
foreach(['page', 'pageblock', 'tag'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `'.$table.'` \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8;/s', $schema, $match)) throw new RuntimeException('Missing schema for '.$table);
	$adapter->query($match[0]);
}
$context = new DEEC_Site_Context(['id' => 1, 'clientid' => 7, 'url' => 'https://visibility.example.invalid', 'indexable' => 1], [], ['catalog', 'inquiry', 'cart']);
Zend_Registry::set('SiteContext', $context);
$adapter->insert('category', ['id' => 108, 'parentid' => 0, 'shopid' => 1, 'type' => 'shop', 'title' => 'Exposure fixtures', 'activated' => 1, 'clientid' => 7]);
$slugDb->saveSlug('shops', 'category', 1, 0, 108, 'exposure-fixtures');
$publicDb = new Shops_Model_DbTable_Item();
$enabledIds = $hiddenIds = [];
foreach([1, 0] as $enabled) for($index = 0; $index < 26; $index++) {
	$sku = 'EXPOSURE-'.$enabled.'-'.$index;
	$adapter->insert('item', ['sku' => $sku, 'title' => 'Exposurefixture '.$index, 'clientid' => 7, 'catid' => 0, 'shopid' => 1, 'shopcatid' => 108,
		'shopenabled' => $enabled, 'price' => 10, 'currency' => 'EUR']);
	$id = (int)$adapter->lastInsertId();
	$adapter->insert('media', ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'url' => $sku.'.pdf', 'clientid' => 7]);
	if($enabled) $enabledIds[] = $id; else $hiddenIds[] = $id;
	$slugDb->saveSlug('shops', 'item', 1, 108, $id, strtolower($sku));
}
checkImport($publicDb->countItemsByCategory(108) === 26, 'Public category counts include disabled products');
$first = $publicDb->getItemsByCategory(108, ['order' => 'title', 'sort' => 'ASC', 'limit' => 25])->toArray();
$last = $publicDb->getItemsByCategory(108, ['order' => 'title', 'sort' => 'ASC', 'limit' => 25, 'offset' => 25])->toArray();
$listed = array_map('intval', array_column(array_merge($first, $last), 'id')); sort($listed);
checkImport(count($first) === 25 && count($last) === 1 && $listed === $enabledIds, 'Public pagination skips enabled products or includes disabled ones');
foreach($hiddenIds as $id) {
	$item = $itemDb->getById($id);
	checkImport($item !== null && $publicDb->getById($id) !== null, 'Internal or historical item access lost');
	checkImport($publicDb->getItem($id) === null && $publicDb->getPublicById($id) === null && $publicDb->getItemBySku($item['sku']) === null, 'Disabled ID/SKU remains public');
	checkImport($publicDb->getCartItem($id) === null && $publicDb->getInquiryItemForUpdate($id) === null, 'Disabled item available for commerce/inquiry');
	checkImport(!$publicDb->hasPublicDownload($item['sku'].'.pdf'), 'Disabled product download reference authorized');
}
$paths = new Shops_Model_DbTable_Slug(); $paths->preloadPaths();
$parent = $enabledIds[0]; $child = $hiddenIds[0];
$adapter->update('item', ['parentid' => $parent], ['id = ?' => $child]);
checkImport($publicDb->getItem($parent) !== null && $publicDb->getInquiryVariants($parent) === [], 'Hidden child hides parent or is selectable');
productCsv($itemDb, "sku;shopid;shopcatid\nEXPOSURE-0-0;1;108\n");
checkImport(array_map('intval', array_column($publicDb->getInquiryVariants($parent), 'id')) === [$child], 'Explicitly enabled variant is not selectable');
$adapter->update('item', ['shopenabled' => 0], ['id = ?' => $parent]);
checkImport($publicDb->getInquiryBases([$parent]) === [] && $publicDb->getItem($child) !== null, 'Disabled parent selectable or independently enabled child incorrectly hidden');
$adapter->update('item', ['shopenabled' => 1], ['id = ?' => $parent]);
$adapter->update('item', ['shopenabled' => 0], ['id = ?' => $child]);

$adapter->insert('slugredirect', ['clientid' => 7, 'shopid' => 1, 'module' => 'shops', 'controller' => 'item', 'entityid' => $parent, 'path' => 'old-exposure', 'pathhash' => hash('sha256', 'old-exposure')]);
$redirects = new Shops_Model_DbTable_Slugredirect();
$path = $paths->getPublicPath('item', $parent);
checkImport($path && $redirects->resolvePath('old-exposure') === $path && $paths->resolvePath($path), 'Enabled routing/redirect contract failed');
$search = new Shops_Model_Search($context);
$result = $search->search('exposurefixture', 1, 'item');
checkImport($result['total'] === 26 && count($result['results']) === 20 && $result['pages'] === 2, 'Search counts or first page include hidden products');
$result = $search->search('exposurefixture', 2, 'item');
checkImport(count($result['results']) === 6 && !array_intersect(array_column($result['results'], 'id'), $hiddenIds), 'Search pagination exposes disabled products');
$adapter->update('item', ['shopenabled' => 0], ['id = ?' => $parent]);
checkImport($paths->getPublicPath('item', $parent) === null && $paths->resolvePath($path) === null && $redirects->resolvePath('old-exposure') === null, 'Cached/current/historical slug exposes disabled product');
checkImport($search->search('exposurefixture', 1, 'item')['total'] === 25 && $publicDb->countItemsByCategory(108) === 25, 'Cached search or category count exposes disabled product');
checkImport(!$publicDb->hasPublicDownload('EXPOSURE-1-0.pdf') && $publicDb->hasPublicDownload('EXPOSURE-1-1.pdf'), 'Download reference scope is inconsistent');

$adapter->insert('media', ['parentid' => $hiddenIds[1], 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'url' => 'shared-public.pdf', 'clientid' => 7]);
checkImport(!$publicDb->hasPublicDownload('shared-public.pdf'), 'Hidden-only download reference authorized');
$adapter->insert('media', ['parentid' => $enabledIds[1], 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'url' => 'shared-public.pdf', 'clientid' => 7]);
checkImport($publicDb->hasPublicDownload('shared-public.pdf'), 'Hidden product broke an enabled product shared download');
$publicOptionDb = new Shops_Model_DbTable_Itemopt();
foreach([null, $hiddenIds[1], $enabledIds[1]] as $accessoryId) {
	$adapter->insert('itemopt', ['parentid' => $enabledIds[2], 'optsetid' => 0, 'itemid' => $accessoryId, 'title' => 'Accessory exposure fixture', 'clientid' => 7]);
}
checkImport(count($publicOptionDb->getInquiryOptions($enabledIds[2])) === 2 && $publicOptionDb->getPositions($enabledIds[2])->count() === 2, 'Disabled accessory remains selectable in public option lists');
$adapter->update('item', ['shopenabled' => 0], ['id = ?' => $enabledIds[1]]);
checkImport(count($publicOptionDb->getInquiryOptions($enabledIds[2])) === 1, 'Accessory selection reused stale public state');
$adapter->update('item', ['shopenabled' => 1], ['id = ?' => $enabledIds[1]]);
class VisibilityDocumentPayload extends Shops_Service_DocumentPayloadService
{
	public function itemData($positions): array { return $this->getItemData($positions); }
}
$documentItems = (new VisibilityDocumentPayload())->itemData(new Zend_Db_Table_Rowset(['data' => [['id' => 999, 'itemid' => $parent]]]));
checkImport(isset($documentItems['items'][$parent]) && (int)$documentItems['items'][$parent]['shopenabled'] === 0, 'Disabled article disappeared from historical document payload');

// Enabled rows still require tenant, shop, deleted-state and active category restrictions.
foreach([['clientid' => 8], ['shopid' => 3], ['deleted' => 1]] as $restriction) {
	$id = $enabledIds[1]; $before = $itemDb->getById($id);
	$adapter->update('item', $restriction, ['id = ?' => $id]);
	checkImport($publicDb->getItem($id) === null && $search->search('exposurefixture', 1, 'item')['total'] === 24, 'Enabled product bypassed tenant/shop/deleted restriction');
	$adapter->update('item', array_intersect_key($before, $restriction), ['id = ?' => $id]);
}
$adapter->update('category', ['activated' => 0], 'id = 108');
checkImport($search->search('exposurefixture', 1, 'item')['total'] === 0 && $paths->getPublicPath('item', $enabledIds[1]) === null, 'Inactive category exposed enabled product');
$adapter->update('category', ['activated' => 1], 'id = 108');

require_once $root.'/application/modules/shops/controllers/SitemapController.php';
class VisibilitySitemap extends Shops_SitemapController
{
	public function init() { $this->_siteContext = Zend_Registry::get('SiteContext'); }
	public function xml(): string { return $this->buildXml('https://visibility.example.invalid', new Shops_Model_DbTable_Slug()); }
}
$sitemap = (new VisibilitySitemap($request, $response))->xml();
checkImport(!str_contains($sitemap, 'exposure-0-') && !str_contains($sitemap, 'exposure-1-0<') && str_contains($sitemap, 'exposure-1-1<'), 'Sitemap exposes disabled products or omits enabled ones');
$internalSnapshot = $adapter->fetchAll('SELECT * FROM salesorderpos');
checkImport($history === $internalSnapshot, 'Public visibility changed historical ERP positions');
echo "PASS: public visibility database listings, pagination, search, variants, identifiers, slugs, redirects, downloads, sitemap and history\n";
