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
		'shopenabled' => $enabled, 'price' => 10, 'currency' => 'EUR', 'taxid' => 1]);
	$id = (int)$adapter->lastInsertId();
	// A picture makes the product a feed entry; the download serves the public download reference checks.
	$adapter->insert('media', ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => $sku.'.png', 'clientid' => 7]);
	$adapter->insert('media', ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'url' => $sku.'.pdf', 'clientid' => 7]);
	if($enabled) $enabledIds[] = $id; else $hiddenIds[] = $id;
	$slugDb->saveSlug('shops', 'item', 1, 108, $id, strtolower($sku));
}
// A public product without a valid tax rate (VAT 1 of product-import-db.php is the tenant's only rate): it stays
// reachable but has no gross price, so the product feed leaves it out.
$adapter->insert('category', ['id' => 109, 'parentid' => 0, 'shopid' => 1, 'type' => 'shop', 'title' => 'Untaxed fixtures', 'activated' => 1, 'clientid' => 7]);
$slugDb->saveSlug('shops', 'category', 1, 0, 109, 'untaxed-fixtures');
$adapter->insert('item', ['sku' => 'UNTAXED-1', 'title' => 'Untaxed product', 'clientid' => 7, 'catid' => 0, 'shopid' => 1, 'shopcatid' => 109,
	'shopenabled' => 1, 'price' => 10, 'currency' => 'EUR', 'taxid' => null]);
$untaxedId = (int)$adapter->lastInsertId();
$adapter->insert('media', ['parentid' => $untaxedId, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'UNTAXED-1.png', 'clientid' => 7]);
$slugDb->saveSlug('shops', 'item', 1, 109, $untaxedId, 'untaxed-1');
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
// Every public read path agrees on one item rule, tenant and website scope included.
$matrixId = $enabledIds[3];
$adapter->insert('itemopt', ['parentid' => $enabledIds[4], 'optsetid' => 0, 'itemid' => $matrixId, 'title' => 'Matrix accessory', 'clientid' => 7]);
$paths = static function(int $id) use ($publicDb, $search, $publicOptionDb, $adapter, $enabledIds): array {
	$candidates = $adapter->fetchCol((new Items_Service_SelectionCandidates(7, 1))->query()->where('i.id = ?', $id));
	$published = $adapter->fetchCol(Items_Service_SelectionStore::published($adapter->select()->from(['i' => 'item'], ['id'])->where('i.clientid = ?', 7)->where('i.id = ?', $id), 1));
	$options = array_map('intval', array_column($publicOptionDb->getInquiryOptions($enabledIds[4]), 'itemid'));
	return ['item' => $publicDb->getItem($id) !== null, 'cart' => $publicDb->getCartItem($id) !== null,
		'search' => in_array($id, array_map('intval', array_column($search->search('exposurefixture', 1, 'item')['results'] ?? [], 'id')), true)
			|| in_array($id, array_map('intval', array_column($search->search('exposurefixture', 2, 'item')['results'] ?? [], 'id')), true),
		'candidates' => $candidates === [(string)$id] || $candidates === [$id], 'published' => $published === [(string)$id] || $published === [$id],
		'accessory' => in_array($id, $options, true)];
};
$visible = $paths($matrixId);
checkImport(!in_array(false, $visible, true), 'Enabled product missing from a public path: '.json_encode($visible));
foreach([['clientid' => 8], ['shopid' => 3], ['deleted' => 1], ['shopenabled' => 0], ['lifecycle' => 'archived'], ['lifecycle' => 'discontinued'], ['lifecycle' => 'in_development'], ['lifecycle' => 'unknown']] as $restriction) {
	$before = $itemDb->getById($matrixId);
	$adapter->update('item', $restriction, ['id = ?' => $matrixId]);
	$hidden = $paths($matrixId);
	checkImport(!in_array(true, $hidden, true), 'Public path ignores '.json_encode($restriction).': '.json_encode($hidden));
	$adapter->update('item', array_intersect_key($before, $restriction), ['id = ?' => $matrixId]);
}
$adapter->update('category', ['activated' => 0], 'id = 108');
$hidden = $paths($matrixId);
checkImport(!$hidden['search'] && !$hidden['candidates'] && !$hidden['published'] && !$hidden['accessory'], 'Inactive category exposed a product on a category-scoped path: '.json_encode($hidden));
$adapter->update('category', ['activated' => 1], 'id = 108');
checkImport($paths($matrixId) === $visible, 'Restoring the product did not restore every public path');
$adapter->update('item', ['lifecycle' => 'phasing_out'], ['id = ?' => $matrixId]);
checkImport($paths($matrixId) === $visible, 'Phasing out product left a public path of the current range');
$adapter->update('item', ['lifecycle' => 'active'], ['id = ?' => $matrixId]);
// An archived parent looks nonexistent although its variant stays released; the product status is not inherited.
$adapter->update('item', ['shopenabled' => 1, 'lifecycle' => 'archived'], ['id = ?' => $parent]);
$adapter->update('item', ['shopenabled' => 1], ['id = ?' => $child]);
checkImport($publicDb->getItem($parent) === null && $publicDb->getInquiryBases([$parent]) === [] && $publicDb->getItem($child) !== null, 'Archived parent is public or its status was inherited by the variant');
checkImport((new Shops_Model_DbTable_Slug())->getPublicPath('item', $parent) === null && $redirects->resolvePath('old-exposure') === null && !$publicDb->hasPublicDownload('EXPOSURE-1-0.pdf'), 'Path, redirect or download exposes an archived product');
checkImport(!str_contains((new VisibilitySitemap($request, $response))->xml(), 'exposure-1-0<'), 'Sitemap exposes an archived product');
checkImport($itemDb->getById($parent)['lifecycle'] === 'archived' && $itemDb->getById($child)['lifecycle'] === 'active', 'Product status changed on its own');
$adapter->update('item', ['shopenabled' => 0, 'lifecycle' => 'active'], ['id = ?' => $parent]);
$adapter->update('item', ['shopenabled' => 0], ['id = ?' => $child]);

$internalSnapshot = $adapter->fetchAll('SELECT * FROM salesorderpos');
checkImport($history === $internalSnapshot, 'Public visibility changed historical ERP positions');
echo "PASS: public visibility database listings, pagination, search, variants, identifiers, slugs, redirects, downloads, sitemap and history\n";
