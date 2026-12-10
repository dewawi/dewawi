<?php

// Included by product-import-db.php on its disposable database only.
if(!isset($socket) || !str_starts_with($socket, '/tmp/dewawi-attribute-import-db-')) throw new RuntimeException('Isolated import socket required');

$adapter->insert('shop', ['id' => 3, 'title' => 'Second own shop', 'clientid' => 7]);
foreach([[103, 3, 7], [104, 2, 8], [105, 1, 8]] as [$category, $shop, $owner]) {
	$adapter->insert('category', ['id' => $category, 'parentid' => 0, 'shopid' => $shop, 'type' => 'shop', 'title' => 'Scoped catalog', 'activated' => 1, 'clientid' => $owner]);
}
$slugDb->saveSlug('shops', 'category', 3, 0, 103, 'second-catalog');
productCsv($itemDb, "sku;shopid;shopcatid;title\nVISIBILITY;1;101;Visibility fixture\n");
$visibilityId = (int)$itemDb->getItemBySKU('VISIBILITY')['id'];
checkImport((int)$itemDb->getItem($visibilityId)['shopenabled'] === 1, 'New CSV assignment did not enable visibility');
$visibilityCsv = static fn(string $header, string $values) => productCsv($itemDb, "sku;$header\nVISIBILITY;$values\n");
$visibility = static fn() => array_intersect_key($itemDb->getItem($visibilityId), array_flip(['shopid', 'shopcatid', 'shopenabled']));
$adapter->update('item', ['shopenabled' => 0], ['id = ?' => $visibilityId]);
$hiddenVisibility = $visibility();
$visibilityCsv('price;description', '12.50;Unrelated update');
$visibilityCsv('price;description', '12.50;Unrelated update');
checkImport($visibility() === $hiddenVisibility, 'Repeated unrelated imports published a hidden item');
$visibilityCsv('shopenabled', '0');
checkImport($visibility() === $hiddenVisibility, 'Matching legacy flag changed hidden assignment');
invalidProduct($itemDb, "sku;shopenabled\nVISIBILITY;1\n", 'flag-only publication');
invalidProduct($itemDb, "sku;shopid;shopcatid;shopenabled\nVISIBILITY;1;101;0\n", 'contradictory complete assignment');
$visibilityCsv('shopid', '1');
checkImport((int)$visibility()['shopenabled'] === 1 && (int)$visibility()['shopcatid'] === 101, 'Shop confirmation did not enable the retained category');
$visibleAssignment = $visibility();
$visibilityCsv('description', 'Another unrelated update');
checkImport($visibility() === $visibleAssignment, 'Unrelated import changed visible assignment');
invalidProduct($itemDb, "sku;shopenabled\nVISIBILITY;0\n", 'flag-only unpublication');
$visibilityCsv('shopcatid;shopenabled', '100;1');
$visibilityCsv('shopcatid;shopenabled', '100;1');
checkImport((int)$visibility()['shopcatid'] === 100 && (int)$visibility()['shopenabled'] === 1, 'Repeated category-only reassignment failed');
$visibilityCsv('shopid', '3');
checkImport((int)$visibility()['shopid'] === 3 && $visibility()['shopcatid'] === null && (int)$visibility()['shopenabled'] === 0, 'Shop change retained an old category or visibility');
$visibilityCsv('shopcatid', '103');
checkImport((int)$visibility()['shopenabled'] === 1, 'Completing a draft assignment did not publish');
foreach(["1;103", "2;104", "1;105", "1;102", "1;999999"] as $invalidAssignment) {
	invalidProduct($itemDb, "sku;shopid;shopcatid\nVISIBILITY;$invalidAssignment\n", 'cross-shop, foreign or invalid category');
}
$visibilityCsv('shopcatid', '');
checkImport($visibility()['shopcatid'] === null && (int)$visibility()['shopenabled'] === 0, 'Blank category did not retain a disabled draft');
invalidProduct($itemDb, "sku;shopid;shopenabled\nVISIBILITY;0;1\n", 'contradictory detachment');
$visibilityCsv('shopid;shopenabled', '0;0');
$visibilityCsv('shopid', '0');
checkImport((int)$visibility()['shopid'] === 0 && $visibility()['shopcatid'] === null && (int)$visibility()['shopenabled'] === 0, 'Repeated detachment failed');

// Explicit model client context must also scope normalization when the registry differs.
$foreignItemDb = (new Items_Model_DbTable_Item(['db' => $adapter]))->setClientId(8);
$adapter->insert('item', ['sku' => 'FOREIGN-VISIBILITY', 'catid' => 0, 'clientid' => 8, 'shopid' => 2]);
$foreignPrepared = Items_Service_CsvImport::transaction($adapter, 8, ['item'], static fn() => $foreignItemDb->prepareImport([['sku' => 'FOREIGN-VISIBILITY', 'shopid' => '2', 'shopcatid' => '104', '_line' => 2]]));
checkImport($foreignPrepared[0][1]['shopenabled'] === 1, 'Explicit import tenant context was lost during normalization');

require_once $root.'/application/modules/items/controllers/ItemController.php';
class ShopVisibilityController extends Items_ItemController
{
	public function init() { $this->view = new Zend_View(); }
	public function autosave(DEEC_Form $form, int $id, array $post)
	{
		$this->getRequest()->setPost($post);
		$db = new Items_Model_DbTable_Item();
		return $this->handleEditAjaxSave($form, $db, $id, $db->getById($id));
	}
	public function normalizeForm(DEEC_Form $form, int $id, array $post): array
	{
		if(!$form->isValid($post)) throw new RuntimeException('Invalid full item form: '.json_encode($form->getErrors()));
		$db = new Items_Model_DbTable_Item();
		return $this->beforeEditSave($form->getFilteredValues(), $db->getById($id));
	}
}
Zend_Registry::set('Zend_Locale', new Zend_Locale('en_US'));
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->addControllerDirectory($root.'/application/modules/items/controllers', 'items');
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
$request = (new Zend_Controller_Request_Http())->setModuleName('items')->setControllerName('item')->setActionName('edit');
$response = new Zend_Controller_Response_HttpTestCase();
Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$controller = new ShopVisibilityController($request, $response);
$assignmentService = new Items_Service_ShopAssignment();
$visibilityForm = new Items_Form_Item();
$visibilityForm->configureShopAssignment($assignmentService->getShopOptions(), $assignmentService->getCategoryOptions(1), 1, 101);
$visibilityForm->addOptions('taxid', [1 => 'VAT'], 'replace');
$visibilityForm->addOptions('currency', ['EUR' => 'Euro'], 'replace');
$adapter->insert('warehouse', ['id' => 1, 'code' => 'TEST', 'title' => 'Test warehouse', 'clientid' => 7]);
$visibilityForm->addOptions('warehouseid', [1 => 'Test warehouse'], 'replace');
$adapter->update('item', ['shopid' => 1, 'shopcatid' => 101, 'shopenabled' => 0], ['id = ?' => $visibilityId]);
$adapter->insert('item', ['sku' => 'VISIBILITY-VARIANT', 'catid' => 0, 'parentid' => $visibilityId, 'shopid' => 1, 'shopcatid' => 101, 'clientid' => 7]);
$variantVisibilityId = (int)$adapter->lastInsertId();
$controller->autosave($visibilityForm, $visibilityId, ['price' => '13.50']);
checkImport((int)$visibility()['shopenabled'] === 0 && (int)$itemDb->getItem($variantVisibilityId)['shopenabled'] === 0, 'Price autosave published existing hidden items');
$controller->autosave($visibilityForm, $visibilityId, ['shopcatid' => '101']);
checkImport((int)$visibility()['shopenabled'] === 1 && (int)$itemDb->getItem($variantVisibilityId)['shopenabled'] === 1, 'Assignment autosave did not enable parent and variant');
$oldVisibilitySlug = $slugDb->getEntitySlug('shops', 'item', $visibilityId)['slug'];
$controller->autosave($visibilityForm, $visibilityId, ['shopcatid' => '100']);
checkImport($slugDb->getEntitySlug('shops', 'item', $visibilityId)['slug'] === $oldVisibilitySlug, 'Category autosave changed the established slug');
$controller->autosave($visibilityForm, $visibilityId, ['shopid' => '0', 'shopcatid' => '0']);
checkImport((int)$visibility()['shopenabled'] === 0 && (int)$itemDb->getItem($variantVisibilityId)['shopenabled'] === 0, 'Shop removal did not disable parent and variant');
$adapter->update('item', ['shopid' => 1, 'shopcatid' => 101, 'shopenabled' => 0], ['id = ?' => $visibilityId]);
$fullVisibilityPost = array_replace($itemDb->getItem($visibilityId), ['type' => 'stockItem', 'taxid' => '1', 'currency' => 'EUR', 'warehouseid' => '1', 'uomid' => '0', 'manufacturerid' => '0', 'deliverytime' => '0', 'deliverytimeoos' => '0']);
unset($fullVisibilityPost['modified'], $fullVisibilityPost['created']);
$fullVisibilityValues = $controller->normalizeForm($visibilityForm, $visibilityId, $fullVisibilityPost);
checkImport($fullVisibilityValues['shopenabled'] === 1, 'Full item form did not normalize a confirmed hidden assignment');
$controller->autosave($visibilityForm, $visibilityId, array_intersect_key($fullVisibilityPost, ['shopid' => true, 'shopcatid' => true]));

// The existing public reader contracts consume the normalized state immediately.
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 7], [], ['catalog', 'inquiry', 'cart']));
$publicVisibilityDb = new Shops_Model_DbTable_Item();
checkImport($publicVisibilityDb->getCartItem($visibilityId) !== null && $publicVisibilityDb->getInquiryBases([$visibilityId]) !== [], 'Confirmed item unavailable to cart/inquiry');
$visibilityCsv('shopcatid', '0');
checkImport($publicVisibilityDb->getCartItem($visibilityId) === null && $publicVisibilityDb->getInquiryBases([$visibilityId]) === [], 'Draft remained available to cart/inquiry');
$visibilityCsv('shopid', '0');
checkImport(!in_array($visibilityId, array_map('intval', array_column($publicVisibilityDb->getItemsByCategory(101)->toArray(), 'id')), true), 'Detached item remained in the old public category');
echo "PASS: shop visibility CSV, legacy assertions, autosave, full form normalization, variants and public consumers\n";
