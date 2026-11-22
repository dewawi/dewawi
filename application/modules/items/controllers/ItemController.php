<?php

class Items_ItemController extends DEEC_Controller_Action
{
	protected function buildIndexView(): void
	{
		$list = $this->buildListView([
			'viewKey' => 'items',
			'list' => 'Items_Model_List_Items',
			'entity' => Items_Model_Entity_Item::listConfig(),
		]);

		$categoryDb = new Application_Model_DbTable_Category();

		$options = $list->getOptions();
		$options['categoryEntities'] = $categoryDb->getCategories('item');

		$list->setOptions($options);
	}

	protected function buildEditViewModel(
		int $id,
		array $row
	): array {
		$attributeDb = new Items_Model_DbTable_Itematr();
		$optionDb = new Items_Model_DbTable_Itemopt();
		$optionSetDb = new Items_Model_DbTable_Itemoptset();
		$ledgerDb = new Items_Model_DbTable_Ledger();
		$planningDb = new Items_Model_DbTable_Stockplanning();
		$stockDb = new Items_Model_DbTable_Itemstock();
		$itemDb = new Items_Model_DbTable_Item();
		$mediaDb = new Application_Model_DbTable_Media();

		$variants = [];
		$parent = null;
		$variantOptions = [];
		$variantOptionSets = [];

		if(empty($row['parentid'])) {
			$variants = $itemDb->getVariants(
				$id
			);

			foreach(
				$optionSetDb->getPositionSets($id)
				as $set
			) {
				$options = $optionDb->getPositions(
					$id,
					(int)$set->id
				);

				if(!count($options)) {
					continue;
				}

				$variantOptionSets[] = [
					'set' => $set,
					'options' => $options,
				];
			}
		} else {
			$parent = $itemDb->getById(
				(int)$row['parentid']
			);

			$variantService = new Items_Service_Variant();

			$variantOptions = $variantService->getOptions(
				$id
			);
		}

		$planning = $planningDb->getByItemId($id);
		$media = $mediaDb->getMediaByParentID($id, 'items', 'item')->toArray();
		$clientId = (string)(int)$this->view->client['id'];
		$mediaPath = substr($clientId, 0, 1) . '/' . (strlen($clientId) > 1 ? substr($clientId, 1, 1) : '0') . '/' . $clientId;
		$shopAssignment = (new Items_Service_ShopAssignment())->getStatus($row);
		$shipping = $this->shippingView($id);
		$this->view->headScript()->appendFile($this->view->baseUrl() . '/js/shipping.js');
		$availability = [];
		$planningService = new Items_Service_StockPlanning();
		$warehouseDb = new Application_Model_DbTable_Warehouse();
		foreach($stockDb->getByItemId($id) as $stock) {
			$warehouseId = (int)$stock['warehouseid'];
			$availability[$warehouseId] = $planningService->getAvailability($id, $warehouseId, date('Y-m-d'));
			$warehouse = $warehouseDb->getById($warehouseId);
			$availability[$warehouseId]['warehouse'] = $warehouse['title'] ?? (string)$warehouseId;
		}

		return [
			'item' => $row,
			'itemAttributes' => $attributeDb->getPositions($id),
			'itemOptions' => $optionDb->getPositions($id),
			'itemLedgers' => $ledgerDb->getByItemId($id),
			'itemStockPlanning' => $planning,
			'itemAvailability' => $availability,
			'itemVariants' => $variants,
			'itemVariantOptionSets' => $variantOptionSets,
			'itemParent' => $parent,
			'itemVariantOptions' => $variantOptions,
			'media' => $media,
			'mediaPath' => $mediaPath,
			'subfolders' => [
				'images' => $this->getSubfolders(BASE_PATH . '/media/' . $mediaPath . '/images/'),
			],
			'shopAssignment' => $shopAssignment,
			'shipping' => $shipping,
		];
	}

	protected function shouldPrepareAttachmentDirectory(): bool
	{
		return $this->getRequest()->getActionName() !== 'shipping' && parent::shouldPrepareAttachmentDirectory();
	}

	private function shippingView(int $itemId, array $values = [], array $errors = []): array
	{
		$translator = Zend_Registry::get('DEEC_Translate');
		$translator->load('shipping', dirname(__DIR__, 4) . '/languages/' . $translator->getLocale() . '/admin/shipping.php');
		try { $info = (new Shops_Service_ShippingConfiguration())->itemAssignment($itemId); }
		catch (DomainException $e) { if (in_array($e->getCode(), [403, 404], true)) return ['shopid' => 0]; throw $e; }
		$form = new Admin_Form_Shipping('assignments', ['classid' => $info['classes']], true);
		$form->setValues(array_filter($values ?: $info['values'], 'is_scalar'));
		if (!(new DEEC_Permission($this->_user))->hasPermission('items', 'item', 'edit')) $form->setMode('readonly');
		return $info + ['form' => $form, 'errors' => $errors, 'csrf' => Shops_Service_ShippingConfiguration::csrfToken(),
			'canEdit' => (new DEEC_Permission($this->_user))->hasPermission('items', 'item', 'edit')];
	}

	public function shippingAction()
	{
		$request = $this->getRequest();
		if (!$request->isPost()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$post = (array)$request->getPost();
		if (!Shops_Service_ShippingConfiguration::validCsrf($post['csrf'] ?? null)) throw new Zend_Controller_Action_Exception('Forbidden', 403);
		unset($post['csrf']);
		$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if (!$id) throw new Zend_Controller_Action_Exception('Not found', 404);
		$result = (new Shops_Service_ShippingConfiguration())->saveItemAssignment($id, $post);
		if (!$result['errors']) { $this->_flashMessenger->addMessage('MESSAGES_SAVED'); return $this->_helper->redirector->gotoSimple('edit', 'item', 'items', ['id' => $id]); }
		$this->getResponse()->setHttpResponseCode(422);
		$this->view->shipping = $this->shippingView($id, $post, $result['errors']);
		$this->view->headScript()->appendFile($this->view->baseUrl() . '/js/shipping.js');
	}

	protected function getCreateData(): array
	{
		$catid = (int)$this->_getParam('catid', 0);

		$taxrates = new Application_Model_DbTable_Taxrate();
		$taxrate = $taxrates->getPrimaryTaxrate();

		$currencies = new Application_Model_DbTable_Currency();
		$currency = $currencies->getPrimaryCurrency();

		return [
			'catid' => $catid,
			'taxid' => (int)$taxrate['id'],
			'currency' => $currency['code'],
			'inventory' => 1,
			'shopid' => 0,
			'quantity' => 0,
		];
	}

	protected function getEditForm(): array
	{
		$formData = parent::getEditForm();

		$id = (int)$this->_getParam('id', 0);

		if($id < 1) {
			return $formData;
		}

		$itemDb = new Items_Model_DbTable_Item();
		$item = $itemDb->getById(
			$id
		);
		$shopAssignment = new Items_Service_ShopAssignment();
		$shopOptions = $shopAssignment->getShopOptions();
		$shopId = (int)($item['shopid'] ?? 0);
		$postShopId = $this->getRequest()->getPost('shopid', null);

		if ($postShopId !== null && is_scalar($postShopId)) $shopId = (int)$postShopId;

		$categoryOptions = $shopAssignment->getCategoryOptions($shopId);
		$formData['form']->configureShopAssignment(
			$shopOptions,
			$categoryOptions,
			(int)($item['shopid'] ?? 0),
			(int)($item['shopcatid'] ?? 0)
		);
		$formData['options']['shopid'] = $shopOptions;
		$formData['options']['shopcatid'] = $categoryOptions;

		if(
			$item
			&& !empty($item['parentid'])
		) {
			$formData['form']->setVariantMode();
		}

		return $formData;
	}

	protected function beforeEditSave(
		array $values,
		array $row
	): array {
		$values = (new Items_Service_ShopAssignment())->normalize($values, $row);
		$this->validateReferenceValues($values, $row);

		if(empty($row['parentid'])) {
			return $values;
		}

		return array_diff_key(
			$values,
			array_flip(
				Items_Model_Entity_Item::inheritedFields()
			)
		);
	}

	protected function validateReferenceValues(array $values, array $row): void
	{
		$references = [
			'catid' => [Application_Model_DbTable_Category::class, true],
			'taxid' => [Admin_Model_DbTable_Taxrate::class, true],
			'warehouseid' => [Application_Model_DbTable_Warehouse::class, false],
			'uomid' => [Application_Model_DbTable_Uom::class, true],
			'manufacturerid' => [Application_Model_DbTable_Manufacturer::class, true],
			'deliverytime' => [Application_Model_DbTable_Deliverytime::class, true],
			'deliverytimeoos' => [Application_Model_DbTable_Deliverytime::class, true],
		];

		foreach($references as $field => [$class, $allowZero]) {
			if(!array_key_exists($field, $values) || (string)$values[$field] === (string)($row[$field] ?? '')) continue;
			if(!is_int($values[$field])) throw new InvalidArgumentException('Invalid item reference');

			$id = $values[$field];
			if($id === 0 && $allowZero) continue;
			if($id <= 0) throw new InvalidArgumentException('Invalid item reference');

			$reference = (new $class())->getById($id);
			if(!$reference || ($field === 'catid' && ($reference['type'] ?? '') !== 'item')) {
				throw new InvalidArgumentException('Invalid item reference');
			}
		}

		if(array_key_exists('currency', $values) && (string)$values['currency'] !== (string)($row['currency'] ?? '')) {
			$currencies = (new Application_Model_DbTable_Currency())->getCurrencies();
			if(!is_string($values['currency']) || !array_key_exists($values['currency'], $currencies)) {
				throw new InvalidArgumentException('Invalid item currency');
			}
		}

		if(array_key_exists('type', $values) && (string)$values['type'] !== (string)($row['type'] ?? '')
			&& !in_array($values['type'], ['stockItem', 'deliveryItem', 'service'], true)) {
			throw new InvalidArgumentException('Invalid item type');
		}
	}

	public function getAction()
	{
		$shopId = $this->_getParam('shopid', null);

		if ($shopId === null) return parent::getAction();

		$this->disableView();
		$shopId = is_scalar($shopId) ? (int)$shopId : 0;
		$options = (new Items_Service_ShopAssignment())->getCategoryOptions($shopId);

		foreach ($options as &$label) $label = $this->view->translate((string)$label);
		unset($label);

		return $this->_helper->json(['ok' => true, 'options' => $options]);
	}

	protected function afterEditSave(
		int $id,
		array $values,
		array $oldRow
	): void {
		if(!empty($oldRow['parentid'])) {
			return;
		}

		$variantService = new Items_Service_Variant();

		$variantService->syncInheritedFields(
			$id,
			$values
		);

		if (!array_intersect_key($values, array_flip(['shopid', 'shopcatid']))) return;

		$item = array_replace($oldRow, $values);
		$this->saveShopSlug($id, $item);

		foreach ((new Items_Model_DbTable_Item())->getVariants($id) as $variant) {
			$this->saveShopSlug((int)$variant->id, $variant->toArray());
		}
	}

	protected function saveShopSlug(int $id, array $item): void
	{
		$shopId = (int)($item['shopid'] ?? 0);
		$shopCategoryId = (int)($item['shopcatid'] ?? 0);
		$slugDb = new Admin_Model_DbTable_Slug();

		if($shopId <= 0 || $shopCategoryId <= 0) {
			$slugDb->saveSlug('shops', 'item', 0, 0, $id);
			return;
		}

		$slug = $slugDb->getEntitySlug('shops', 'item', $id);
		$slugValue = !$slug || empty($slug['slug'])
			? (string)($item['sku'] ?? $id)
			: null;

		$slugDb->saveSlug('shops', 'item', $shopId, $shopCategoryId, $id, $slugValue);
	}

	protected function afterDelete(int $id, array $row): void
	{
		(new Ebay_Model_DbTable_Listing())->setClientId((int)$row['clientid'])->deleteListingByItemID($id);
		$slugDb = new Admin_Model_DbTable_Slug();
		$slugDb->saveSlug('shops', 'item', 0, 0, $id);
	}

	public function downloadAction()
	{
		$this->_helper->getHelper('layout')->disableLayout();

		$id = $this->_getParam('id', 0);
		$catid = $this->_getParam('catid', 0);

		if($id) {
			$this->_helper->viewRenderer->setRender('pdf');
			//$this->_helper->viewRenderer->setNoRender();

			$itemDb = new Items_Model_DbTable_Item();
			$item = $itemDb->getItem($id);

			//Get attribute sets
			$attributeSetsDb = new Items_Model_DbTable_Itematrset();
			$attributeSets = $attributeSetsDb->getPositionSets($item['id']);

			//Get attributes
			$attributesDb = new Items_Model_DbTable_Itematr();
			$attributes = $attributesDb->getPositions($item['id']);

			//Get images
			$imagesDb = new Application_Model_DbTable_Media();
			$images = $imagesDb->getMediaByParentID($item['id'], 'items', 'item');

			//Attributes
			$attributesByGroup = array();
			$attributesDb = new Items_Model_DbTable_Itematr();
			foreach($attributeSets as $id => $attributeSet) {
				$attributesByGroup[$id] = array();
				$attributesByGroup[$id]['title'] = $attributeSet['title'];
				$attributesByGroup[$id]['description'] = $attributeSet['description'];
				$attributesByGroup[$id]['attributes'] = $attributesDb->getPositions($item['id'], $attributeSet['id']);
			}
			$otherAttributes = $attributesDb->getPositions($item['id'], 0);
			if(count($otherAttributes)) {
				$attributesByGroup[] = array(
					'title' => 'Sonstiges',
					'description' => '',
					'attributes' => $otherAttributes
				);
			}

			$this->view->item = $item;
			$this->view->images = $images;
			$this->view->attributesByGroup = $attributesByGroup;
		}
	}

	public function importAction()
	{
		$request = $this->getRequest();

		$form = new Items_Form_Import();

		if($request->isPost()) {
			$formData = $request->getPost();
			if($form->isValid($formData)) {

				$clientid = $this->view->client['id'];
				$dir1 = substr($clientid, 0, 1);
				if(strlen($clientid) > 1) $dir2 = substr($clientid, 1, 1);
				else $dir2 = '0';

				if(!file_exists(BASE_PATH.'/files/import/'.$dir1.'/'.$dir2.'/'.$clientid.'/')) {
					mkdir(BASE_PATH.'/files/import/'.$dir1.'/'.$dir2.'/'.$clientid.'/', 0777, true);
				}

				/* Uploading Document File on Server */
				$upload = new Zend_File_Transfer_Adapter_Http();
				$upload->setDestination(BASE_PATH.'/files/import/'.$dir1.'/'.$dir2.'/'.$clientid.'/');
				try {
					// upload received file(s)
					$upload->receive();
				} catch (Zend_File_Transfer_Exception $e) {
					$e->getMessage();
				}
				$file = $upload->getFileName();
				$data = fopen($file, 'r');

				//Get manufacturers
				$manufacturersDb = new Application_Model_DbTable_Manufacturer();
				$manufacturers = $manufacturersDb->getManufacturers();

				//Get delivery times
				$deliverytimesDb = new Application_Model_DbTable_Deliverytime();
				$deliverytimes = $deliverytimesDb->getDeliverytimes();

				//Get uoms
				$uomsDb = new Application_Model_DbTable_Uom();
				$uoms = $uomsDb->getUoms();

				//Get tax rates
				$taxratesDb = new Application_Model_DbTable_Taxrate();
				$taxrates = $taxratesDb->getTaxRates();

				//Get currencies
				$currenciesDb = new Application_Model_DbTable_Currency();
				$currencies = $currenciesDb->getCurrencies();

				if($data && ($data !== FALSE)) {
					$map = array();
					$dataTemplate = array();
					$itemDb = new Items_Model_DbTable_Item();
					$itemInfo = $itemDb->getInfo();
					$itemMedia = new Application_Model_DbTable_Media();
					$itemAttribute = new Items_Model_DbTable_Itematr();
					$itemAttributeSet = new Items_Model_DbTable_Itematrset();
					$itemOption = new Items_Model_DbTable_Itemopt();
					$itemOptionSet = new Items_Model_DbTable_Itemoptset();
					$ebayAccountDb = new Ebay_Model_DbTable_Account();
					$ebayListingDb = new Ebay_Model_DbTable_Listing();

					//Get categories
					$itemCategoryIndex = $this->getProductCategoryIndex('item');
					$shopCategoryIndex = $this->getProductCategoryIndex('shop');

					//print_r($shopCategoryIndex);

					//Get
					if($formData['separator'] == 'comma') $separator = ',';
					if($formData['separator'] == 'semicolon') $separator = ';';
					if($formData['delimiter'] == 'single') $delimeter = "'";
					if($formData['delimiter'] == 'double') $delimeter = '"';

					$row = 0;
					$rowsUpdated = 0;
					$rowsCreated = 0;
					while(($datacsv = fgetcsv($data, 0, $separator, $delimeter)) !== FALSE) {
						if($row == 0) {
							foreach($datacsv as $pos => $attr) {
								if($attr) {
									$map[$attr] = $pos;
								}
							}
						//if(count($map) > 1) {
						//SKU is mandatory
						} elseif(isset($map['sku']) && isset($datacsv[$map['sku']]) && $datacsv[$map['sku']]) {
							//print_r($itemInfo);
							$images = array();
							$medias = array();
							$attributes = array();
							$options = array();
							$placeholders = array();
							$updateData = array();
							$shopData = array();
							foreach($map as $attr => $pos) {
								if(isset($datacsv[$map[$attr]])) {
									if(array_search($attr, $itemInfo)) {
										if($attr == 'weight') {
											if(is_numeric($datacsv[$map['weight']])) $updateData['weight'] = $datacsv[$map['weight']];
										} elseif($attr == 'price') {
											if(isset($map['dewawidiscount']) && $datacsv[$map['dewawidiscount']]) {
												$updateData['price'] = $datacsv[$map['price']] * (100 - $datacsv[$map['dewawidiscount']])/100;
											} elseif($datacsv[$map[$attr]]) {
												if(is_numeric($datacsv[$map[$attr]])) {
													$updateData['price'] = $datacsv[$map[$attr]];
												} else {
													echo 'Price is not numeric for '.$datacsv[$map['sku']].': '.$datacsv[$map[$attr]]."<br>";
												}
											}
										} elseif($attr == 'specialprice') {
											if($datacsv[$map[$attr]]) {
												if(is_numeric($datacsv[$map[$attr]])) {
													$updateData['specialprice'] = $datacsv[$map[$attr]];
												} else {
													echo 'Price is not numeric for '.$datacsv[$map['sku']].': '.$datacsv[$map[$attr]]."<br>";
												}
											}
										} elseif($attr == 'quantity') {
											if($datacsv[$map[$attr]] && is_numeric($datacsv[$map[$attr]])) {
												$updateData[$attr] = $datacsv[$map[$attr]];
											} else {
												echo 'Quantity is not numeric for '.$datacsv[$map['sku']].': '.$datacsv[$map[$attr]]."<br>";
											}
										} elseif(($attr == 'deliverytime') || ($attr == 'deliverytimeoos')) {
											if($deliverytimeid = array_search($datacsv[$map[$attr]], $deliverytimes)) {
												$updateData[$attr] = $deliverytimeid;
											} else {
												echo 'No delivery time option found for '.$datacsv[$map['sku']].': '.$datacsv[$map[$attr]]."<br>";
											}
										} elseif($attr == 'currency') {
											if($currencyid = array_search($datacsv[$map[$attr]], $currencies)) {
												$updateData[$attr] = $currencyid;
											} else {
												echo 'No currency option found for '.$datacsv[$map['sku']].': '.$datacsv[$map[$attr]]."<br>";
											}
										} elseif($attr == 'inventory') {
											if($datacsv[$map[$attr]] && is_numeric($datacsv[$map[$attr]])) {
												$updateData[$attr] = $datacsv[$map[$attr]];
											}
										} else {
											$updateData[$attr] = $datacsv[$map[$attr]];
											//var_dump($datacsv[$map[$attr]]);
										}
									} elseif($attr == 'category') {
										$updateData['catid'] = 0;
										$currentCategory = $itemCategoryIndex;
										$itemCategories = explode(' > ', $datacsv[$map['category']]);
										foreach($itemCategories as $itemCategory) {
											if(isset($currentCategory[md5($itemCategory)])) {
												$currentCategory = $currentCategory[md5($itemCategory)];
												$updateData['catid'] = $currentCategory['id'];
												if(isset($currentCategory['childs'])) $currentCategory = $currentCategory['childs'];
											} else {
												$updateData['catid'] = 0;
											}
										}
										if($updateData['catid'] == 0) {
											/* TO DO handle if no category found */
											echo 'No category found for '.$datacsv[$map['sku']].': '.$datacsv[$map['category']]."<br>";
										}
									} elseif($attr == 'shopcategory') {
										$updateData['shopcatid'] = 0;
										$currentCategory = $shopCategoryIndex;
										$shopCategories = explode(' > ', $datacsv[$map['shopcategory']]);
										//print_r($currentCategory);
										foreach($shopCategories as $shopCategory) {
											if(isset($currentCategory[md5($shopCategory)])) {
												$currentCategory = $currentCategory[md5($shopCategory)];
												$updateData['shopcatid'] = $currentCategory['id'];
												if(isset($currentCategory['childs'])) $currentCategory = $currentCategory['childs'];
											} else {
												$updateData['shopcatid'] = 0;
											}
										}
										if($updateData['shopcatid'] == 0) {
											/* TO DO handle if no category found */
											echo 'No shop category found for '.$datacsv[$map['sku']].': '.$datacsv[$map['shopcategory']]."<br>";
										}
										//echo 'Set shop category for '.$datacsv[$map['sku']].': '.$datacsv[$map['shopcategory']].'/'.$updateData['shopcatid']."<br>";
									} elseif($attr == 'uom') {
										if($uomid = array_search($datacsv[$map[$attr]], $uoms)) {
											$updateData['uomid'] = $uomid;
										} else {
											echo 'No uom option found for '.$datacsv[$map['sku']].': '.$datacsv[$map[$attr]]."<br>";
										}
									} elseif($attr == 'manufacturer') {
										if($manufacturerid = array_search($datacsv[$map['manufacturer']], $manufacturers)) {
											$updateData['manufacturerid'] = $manufacturerid;
										} else {
											echo 'No manufacturer found for '.$datacsv[$map['sku']].': '.$datacsv[$map['manufacturer']]."<br>";
										}
									} elseif($attr == 'tax') {
										if($taxid = array_search($datacsv[$map['tax']], $taxrates)) {
											$updateData['taxid'] = $taxid;
										} else {
											echo 'No tax rate found for '.$datacsv[$map['tax']].': '.$datacsv[$map['taxid']]."<br>";
										}
									/*} elseif($attr == 'weightunit') {
										if($weightuomid = array_search($datacsv[$map['weightunit']], $uoms)) {
											$updateData['weightuomid'] = $weightuomid;
										}*/
									} elseif((strpos($attr, 'image') !== FALSE) && (strpos($attr, 'url') !== FALSE)) {
										$imageUrl = $datacsv[$map[$attr]];
										$url = '/media/'.$dir1.'/'.$dir2.'/'.$clientid.'/images/';

										if(file_exists(BASE_PATH.$url.$imageUrl)) {
											$imageID = str_replace('image', '', str_replace('url', '', $attr));
											$images[$imageID]['url'] = $imageUrl;
											if(isset($map['image'.$imageID.'ordering']) && $datacsv[$map['image'.$imageID.'ordering']]) {
												$images[$imageID]['ordering'] = $datacsv[$map['image'.$imageID.'ordering']];
											} else {
												$images[$imageID]['ordering'] = $imageID;
											}
										} else {
											echo 'Media file not exists for '.$datacsv[$map['sku']].': '.BASE_PATH.$url.$imageUrl."<br>";
										}
									} elseif((strpos($attr, 'image') !== FALSE) && (strpos($attr, 'title') !== FALSE)) {
										$images[str_replace('image', '', str_replace('title', '', $attr))]['title'] = $datacsv[$map[$attr]];
									} elseif((strpos($attr, 'media') !== FALSE) && (strpos($attr, 'url') !== FALSE)) {
										$mediaUrl = $datacsv[$map[$attr]];
										$url = '/media/'.$dir1.'/'.$dir2.'/'.$clientid.'/downloads/';

										if(file_exists(BASE_PATH.$url.$mediaUrl)) {
											$mediaID = str_replace('media', '', str_replace('url', '', $attr));
											$medias[$mediaID]['url'] = $mediaUrl;
											if(isset($map['media'.$mediaID.'ordering']) && $datacsv[$map['media'.$mediaID.'ordering']]) {
												$medias[$mediaID]['ordering'] = $datacsv[$map['media'.$mediaID.'ordering']];
											} else {
												$medias[$mediaID]['ordering'] = $mediaID;
											}
										} else {
											echo 'Media file not exists for '.$datacsv[$map['sku']].': '.BASE_PATH.$url.$mediaUrl."<br>";
										}
									}
									//Add system variables to placeholders
									if($datacsv[$map[$attr]]) {
										$placeholders[] = array('title' => $attr, 'value' => $datacsv[$map[$attr]]);
									}
								}
							}

							//Create and update the item
							if($item = $itemDb->getItemBySKU($datacsv[$map['sku']])) {
								//Get item attributes and add to placeholders
								$attributes = $itemAttribute->getPositions($item['id'])->toArray();
								foreach($attributes as $attribute) {
									$placeholders[] = array('title' => $attribute['title'], 'value' => $attribute['description']);
								}

								//Search and replace placeholders
								foreach($placeholders as $placeholder) {
									if($placeholder['title'] && $placeholder['value']) {
										//Search and replace placeholders in import data
										foreach($updateData as $key => $value) {
											if(strpos($value, '#'.$placeholder['title'].'#') !== false) {
												$updateData[$key] = str_replace('#'.$placeholder['title'].'#', $placeholder['value'], $value);
											}
										}
										//Search and replace placeholders in image titles
										if(count($images)) {
											foreach($images as $id => $image) {
												if(isset($image['title'])) {
													if(strpos($image['title'], '#'.$placeholder['title'].'#') !== false) {
														$images[$id]['title'] = str_replace('#'.$placeholder['title'].'#', $placeholder['value'], $image['title']);
													}
												}
											}
										}
									}
								}
								//print_r($placeholders);
								//print_r($updateData);
								$adapter = $itemDb->getAdapter();
								$adapter->beginTransaction();
								try {

								//Update eBay listing
								if(isset($map['ebayuserid'])) {
									if($datacsv[$map['ebayuserid']] == 0) {
										$ebayListingDb->deleteListingByItemID($item['id']);
										echo 'Item deleted from eBay: '.$updateData['sku'].', itemid: '.$item['id'].'<br>';
									} elseif($datacsv[$map['ebayuserid']]) {
										$ebayListingDb->deleteListingByItemID($item['id']);
										$ebayAccount = $ebayAccountDb->getAccountByUserID($datacsv[$map['ebayuserid']]);
										$ebayListingData = array();
										$ebayListingData['itemid'] = $item['id'];
										$ebayListingData['accountid'] = $ebayAccount['id'];
										if(isset($map['ebaycategory1'])) $ebayListingData['category1'] = $datacsv[$map['ebaycategory1']];
										if(isset($map['ebaycategory2'])) $ebayListingData['category2'] = $datacsv[$map['ebaycategory2']];
										if(isset($map['ebaystorecategory1'])) $ebayListingData['ebaystorecategory1'] = $datacsv[$map['ebaystorecategory1']];
										if(isset($map['ebaystorecategory2'])) $ebayListingData['ebaystorecategory2'] = $datacsv[$map['ebaystorecategory2']];
										$ebayListingDb->addListing($ebayListingData);
									}
								}

								// Update shop listing
								if(isset($map['shopid'])) {
									$slugDb = new Admin_Model_DbTable_Slug();
									$shopId = (int)($updateData['shopid'] ?? 0);
									$shopCategoryId = (int)($updateData['shopcatid'] ?? 0);

									if($shopId > 0 && $shopCategoryId > 0) {
										$this->saveShopSlug((int)$item['id'], array_replace($item, $updateData));
										echo 'Item added to shop: '.$updateData['sku'].', itemid: '.$item['id'].' to '.$shopId.'<br>';
									} else {
										$updateData['shopid'] = 0;
										$updateData['shopcatid'] = null;
										$slugDb->saveSlug('shops', 'item', 0, 0, (int)$item['id']);
									}
								}

								//print_r($updateData);
								$itemDb->updateItem($item['id'], $updateData);
								$adapter->commit();
								} catch (DomainException $exception) {
									$adapter->rollBack();
									echo htmlspecialchars((string)$this->view->translate($exception->getMessage()), ENT_QUOTES, 'UTF-8') . '<br>';
									$row++;
									continue;
								} catch (Exception $exception) {
									$adapter->rollBack();
									throw $exception;
								}
								++$rowsUpdated;

								//error_log(print_r($updateData,true));

								//Delete existing images
								$itemMedia->deleteMediaByParentID($item['id'], 'items', 'item');

								//Create and update images
								foreach($images as $image) {
									if(isset($image['url']) && $image['url']) {
										$image['parentid'] = $item['id'];
										$image['module'] = 'items';
										$image['controller'] = 'item';
										$image['type'] = 'image';
										//error_log(var_dump($image));
										$itemMedia->addMedia($image);
									}
								}
								foreach($medias as $media) {
									if(isset($media['url']) && $media['url']) {
										$media['parentid'] = $item['id'];
										$media['module'] = 'items';
										$media['controller'] = 'item';
										$media['type'] = 'download';
										//error_log(var_dump($media));
										$itemMedia->addMedia($media);
									}
								}
							} else {
								$updateData['sku'] = $datacsv[$map['sku']];
								if(!isset($updateData['taxid']) || !$updateData['taxid']) {
									//Get primary tax rate
									$taxrates = new Application_Model_DbTable_Taxrate();
									$taxrate = $taxratesDb->getPrimaryTaxrate();
									$updateData['taxid'] = $taxrate['id'];
								}
								if(!isset($updateData['currency']) || !$updateData['currency']) $updateData['currency'] = 'EUR';
								if(!isset($updateData['catid']) || !$updateData['catid']) $updateData['catid'] = 0;
								if(!isset($updateData['minquantity']) || !$updateData['minquantity']) $updateData['minquantity'] = NULL;
								if(!isset($updateData['orderquantity']) || !$updateData['orderquantity']) $updateData['orderquantity'] = NULL;
								if(!isset($updateData['length']) || !$updateData['length']) $updateData['length'] = NULL;
								if(!isset($updateData['width']) || !$updateData['width']) $updateData['width'] = NULL;
								if(!isset($updateData['height']) || !$updateData['height']) $updateData['height'] = NULL;
								if(!isset($updateData['inventory'])) $updateData['inventory'] = 1;

								// Create slug
								$createShopSlug = false;

								if (isset($map['shopid'])) {
									if (isset($datacsv[$map['shopid']]) && is_numeric($datacsv[$map['shopid']]) && $datacsv[$map['shopid']] > 0 && !empty($updateData['shopcatid'])) {
										$createShopSlug = true;
									} else {
										$updateData['shopid'] = 0;
									}
								}

								$adapter = $itemDb->getAdapter();
								$adapter->beginTransaction();
								try {
									$itemid = $itemDb->addItem($updateData);

									if ($createShopSlug) {
										$slugDb = new Admin_Model_DbTable_Slug();
										$slugDb->saveSlug('shops', 'item', (int)$updateData['shopid'], (int)$updateData['shopcatid'], $itemid, (string)$updateData['sku']);
									}

									$adapter->commit();
								} catch (DomainException $exception) {
									$adapter->rollBack();
									echo htmlspecialchars((string)$this->view->translate($exception->getMessage()), ENT_QUOTES, 'UTF-8') . '<br>';
									$row++;
									continue;
								} catch (Exception $exception) {
									$adapter->rollBack();
									throw $exception;
								}
								++$rowsCreated;

								if(isset($map['ebayuserid'])) {
									if($datacsv[$map['ebayuserid']] == 0) {
										$ebayListingDb->deleteListingByItemID($itemid);
										echo 'Item deleted from eBay: '.$updateData['sku'].', itemid: '.$itemid.'<br>';
									} elseif($datacsv[$map['ebayuserid']]) {
										$ebayAccount = $ebayAccountDb->getAccountByUserID($datacsv[$map['ebayuserid']]);
										$ebayListingDb->addListing(array('itemid' => $itemid, 'accountid' => $ebayAccount['id']));
									}
								}

								//Create images
								foreach($images as $image) {
									if(isset($image['url']) && $image['url']) {
										$image['parentid'] = $itemid;
										$image['module'] = 'items';
										$image['controller'] = 'item';
										$image['type'] = 'image';
										//error_log(var_dump($image));
										$itemMedia->addMedia($image);
									}
								}

								//Create and item attributes
								/*$ordering = 1;
								foreach($attributes as $key => $attribute) {
									if(isset($attribute['value']) && $attribute['value']) {
										$attribute['itemid'] = $itemid;
										$attribute['ordering'] = $ordering;
										$itemAttribute->addItemattribute($attribute);
										++$ordering;
									}
								}*/
							}
						} else {
							echo 'There is no SKU column!'."<br>";
						}
						$row++;
					}
					//print_r($map);
					fclose($data);
				} else {
					echo 'ERROR: No data recieved<br>';
				}

				echo ($row-1).' rows are processed<br>';
				echo $rowsUpdated.' existing rows are updated<br>';
				echo $rowsCreated.' new rows are created<br>';

				$this->view->data = $data;
			} else {
				$form->populate($formData);
			}
		}

		$this->view->form = $form;
		$this->view->messages = $this->_flashMessenger->getMessages();
	}

	public function getProductCategoryIndex($type) {
		$categoryDb = new Application_Model_DbTable_Category();
		$categories = $categoryDb->getCategories($type);
		//print_r($categories);
		$categoriesByID = array();
		foreach($categories as $category) {
			$categoriesByID[$category['id']] = array();
			$categoriesByID[$category['id']]['title'] = $category['title'];
			/*if(isset($category['shopid'])) {
				$categoriesByID[$category['id']]['shopid'] = $category['shopid'];
				$categoriesByID[$category['id']]['shopcatid'] = $category['shopcatid'];
			}*/
		}

		$childCategories = array();
		foreach($categories as $category) {
			if(isset($childCategories[$category['parentid']])) {
				array_push($childCategories[$category['parentid']], $category['id']);
			} else {
				$childCategories[$category['parentid']] = array($category['id']);
			}
		}

		$categoryIndex = array();
		foreach($categories as $category) {
			if($category['parentid'] == 0) {
				$categoryIndex[md5($category['title'])]['id'] = $category['id'];
				$categoryIndex[md5($category['title'])]['title'] = $category['title'];
				/*if(isset($category['shopid'])) {
					$categoryIndex[md5($category['title'])]['shopid'] = $category['shopid'];
					$categoryIndex[md5($category['title'])]['shopcatid'] = $category['shopcatid'];
				}*/
				if(isset($childCategories[$category['id']])) {
					$categoryIndex[md5($category['title'])]['childs'] = $this->getSubCategoryIndex($categoriesByID, $childCategories, $category['id']);
				}
			}
		}
		//var_dump($categoriesByID);
		//var_dump($childCategories);
		//var_dump($categoryIndex);

		return $categoryIndex;
	}

	public function getSubCategoryIndex($categoriesByID, $childCategories, $id) {
		$subCategories = array();
		foreach($childCategories[$id] as $child) {
			$subCategories[md5($categoriesByID[$child]['title'])]['id'] = $child;
			$subCategories[md5($categoriesByID[$child]['title'])]['title'] = $categoriesByID[$child]['title'];
			/*if(isset($categoriesByID[$child]['shopid'])) {
				$subCategories[md5($categoriesByID[$child]['title'])]['shopid'] = $categoriesByID[$child]['shopid'];
				$subCategories[md5($categoriesByID[$child]['title'])]['shopcatid'] = $categoriesByID[$child]['shopcatid'];
			}*/
			if(isset($childCategories[$child])) {
				$subCategories[md5($categoriesByID[$child]['title'])]['childs'] = $this->getSubCategoryIndex($categoriesByID, $childCategories, $child);
			}
		}
		return $subCategories;
	}

	// NOTE: This is experimental and not properly tested
	protected function magento($updateDataMagento)
	{
		if(file_exists(BASE_PATH.'/configs/magento.ini')) {
			$magentoConfig = new Zend_Config_Ini(BASE_PATH.'/configs/magento.ini', 'production');
			//$this->_helper->viewRenderer->setNoRender();
			//$this->_helper->getHelper('layout')->disableLayout();

			// Created by Rafael Corrêa Gomes
			// Reference http://devdocs.magento.com/guides/m1x/api/rest/introduction.html#RESTAPIIntroduction-RESTResources
			// Custom Resource
			$apiResources = "products?limit=2";
			// Custom Values
			$isAdminUser = true;
			$adminUrl = "admin";
			$host = $magentoConfig->host;
			$fetchUrl = $magentoConfig->fetchUrl;
			$callbackUrl = $magentoConfig->callbackUrl;
			$consumerKey	= $magentoConfig->consumerKey;
			$consumerSecret = $magentoConfig->consumerSecret;
			// Don't change
			$temporaryCredentialsRequestUrl = $host . "oauth/initiate?oauth_callback=" . urlencode($callbackUrl);
			$adminAuthorizationUrl = ($isAdminUser) ? $host . $adminUrl . "/oauth_authorize" : $host . "oauth/authorize";
			$accessTokenRequestUrl = $host . "oauth/token";
			$apiUrl = $host . "api/rest/";
			//session_start();
			if(!isset($_SESSION['state'])) $_SESSION['state'] = 0;
			if (!isset($_GET['oauth_token']) && isset($_SESSION['state']) && $_SESSION['state'] == 1) {
				$_SESSION['state'] = 0;
			}
			//print_r($_GET);
			//print_r($_SESSION);
			try {
				$authType = ($_SESSION['state'] == 2) ? OAUTH_AUTH_TYPE_AUTHORIZATION : OAUTH_AUTH_TYPE_URI;
				//$oauthClient = new OAuth($consumerKey, $consumerSecret, OAUTH_SIG_METHOD_PLAINTEXT, $authType);
				$oauthClient = new OAuth($consumerKey, $consumerSecret, OAUTH_SIG_METHOD_HMACSHA1, $authType);
				//print_r($oauthClient);
				$oauthClient->enableDebug();
				//print_r('test');
				if (!isset($_GET['oauth_token']) && !$_SESSION['state']) {
					//print_r($temporaryCredentialsRequestUrl);
					$requestToken = $oauthClient->getRequestToken($temporaryCredentialsRequestUrl);
					//print_r($requestToken);
					$_SESSION['secret'] = $requestToken['oauth_token_secret'];
					$_SESSION['state'] = 1;
					header('Location: ' . $adminAuthorizationUrl . '?oauth_token=' . $requestToken['oauth_token']);
					exit;
				} else if ($_SESSION['state'] == 1) {
					$oauthClient->setToken($_GET['oauth_token'], $_SESSION['secret']);
					$accessToken = $oauthClient->getAccessToken($accessTokenRequestUrl);
					$_SESSION['state'] = 2;
					$_SESSION['token'] = $accessToken['oauth_token'];
					$_SESSION['secret'] = $accessToken['oauth_token_secret'];
					//print_r($accessToken);
					//print_r($_SESSION);
					header('Location: ' . $callbackUrl);
					exit;
				} else {
					$oauthClient->setToken($_SESSION['token'], $_SESSION['secret']);
					//$resourceUrl = $apiUrl.$apiResources;
					$oauthClient->fetch($fetchUrl.$updateDataMagento['sku'], array(), 'GET', array('Content-Type' => 'application/json', 'Accept' => '*/*'));
					$product = json_decode($oauthClient->getLastResponse(), true);
					//$product = $oauthClient->getLastResponse();

					$updateData = array();
					foreach($updateDataMagento as $attr => $data) {
						if(array_key_exists($attr, $product)) {
							if($attr == 'weight') {
								$updateData['weight'] = preg_replace("/[^0-9]/", '', $data);
							} else {
								$updateData[$attr] = $data;
							}
						}
					}
					unset($updateData['manufacturer']);
					unset($updateData['refrigerant']);
					unset($updateData['delivery_time']);
					unset($updateData['delivery_time_oos']);
					//print_r($updateData);
					$updateData = json_encode($updateData);

					//print_r($updateData);

					//$updateData['sku'] = $updateDataMagento['sku'];
					//$updateData['name'] = $updateDataMagento['name'];
					//print_r($updateData);
					//print_r($product['sku']);
					//print_r('<br>');
					//print_r($product['entity_id']);
					//print_r('<br>');

					$oauthClient->fetch($fetchUrl.$product['entity_id'], $updateData, 'PUT', array('Content-Type' => 'application/json', 'Accept' => '*/*'));
					//$response = json_decode($oauthClient->getLastResponse(), true);
					//print_r($response);
					//print_r($oauthClient);
					//print_r(opcache_get_status());
				}
			} catch (OAuthException $e) {
				throw $e;
			}
		}
	}

	protected function getSubfolders($directory)
	{
		$subfolders = [];
		if (is_dir($directory)) {
			$items = scandir($directory);
			foreach ($items as $item) {
				if ($item != '.' && $item != '..' && is_dir($directory . $item)) {
					$subfolders[] = $item;
				}
			}
		}
		return $subfolders;
	}

	public function suggestAction()
	{
		$this->disableView();

		$keyword = trim((string)$this->_getParam('q', ''));

		if (mb_strlen($keyword) < 2) {
			return $this->_helper->json([
				'ok' => true,
				'items' => [],
			]);
		}

		$itemDb = new Items_Model_DbTable_Item();

		return $this->_helper->json([
			'ok' => true,
			'items' => $itemDb->suggestItems($keyword, (int)$this->_user['clientid']),
		]);
	}
}
