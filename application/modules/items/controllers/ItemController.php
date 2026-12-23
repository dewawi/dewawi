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
		$ids = [];
		foreach ($list->getItems() as $item) $ids[] = (int)$item->id;
		$options['tagEntities'] = (new Application_Model_DbTable_Tagentity())->getTagEntitiesForParents('items', 'item', $ids);

		$list->setOptions($options);
	}

	protected function buildViewForm(array $row)
	{
		$form = parent::buildViewForm($this->withStock($row));
		$this->_helper->MultiEntityLoader->populate($form, (int)$row['id'], 'items', 'item', (int)$row['clientid']);
		return $form;
	}

	protected function prepareEditRow(array $row): array
	{
		return $this->withStock($row);
	}

	// The read-only stock field shows the physical stock of the item over all warehouses of its tenant.
	private function withStock(array $row): array
	{
		$row['quantity'] = (new Items_Model_DbTable_Itemstock())->setClientId((int)$row['clientid'])->getTotalsByItemId((int)$row['id'])['quantity'];
		return $row;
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
		$this->view->headScript()->appendFile($this->view->baseUrl() . '/js/shipping.js?v=' . substr(hash_file('sha256', dirname(__DIR__, 4) . '/js/shipping.js'), 0, 12));
		$availability = [];
		$planningService = new Items_Service_StockPlanning();
		$stocks = $stockDb->getByItemId($id);
		$ledgers = $ledgerDb->getByItemId($id);
		$warehouses = $this->warehouseTitles(array_merge(array_column($stocks, 'warehouseid'), array_column($planning, 'warehouseid'), array_column($ledgers->toArray(), 'warehouseid')));
		foreach($stocks as $stock) {
			$warehouseId = (int)$stock['warehouseid'];
			$availability[$warehouseId] = $planningService->getAvailability($id, $warehouseId, date('Y-m-d'));
			$availability[$warehouseId]['warehouse'] = $warehouses[$warehouseId];
		}

		return [
			'item' => $row,
			'itemAttributes' => $attributeDb->getPositions($id),
			'itemOptions' => $optionDb->getPositions($id),
			'itemLedgers' => $ledgers,
			'itemStockPlanning' => $planning,
			'itemPlanningReferences' => $planningService->referenceNumbers($planning),
			'itemWarehouses' => $warehouses,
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
		return !in_array($this->getRequest()->getActionName(), ['shipping', 'technical'], true) && parent::shouldPrepareAttachmentDirectory();
	}

	public function technicalAction()
	{
		$this->disableLayout();
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		$request = $this->getRequest(); $service = new Items_Service_TechnicalFiles();
		$this->view->technical = null; $this->view->technicalPreview = null; $this->view->technicalError = null;
		$this->view->bergcoldComparison = null; $this->view->bergcoldInputs = [];
		$this->view->envelopeBatch = null;
		try {
			if(!in_array($request->getMethod(), ['GET', 'POST'], true)) throw new DomainException('Method not allowed', 405);
			$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if(!$id) throw new InvalidArgumentException('Invalid article');
			$this->view->technical = $service->view($id);
			$batchSession = new Zend_Session_Namespace('ArticleTechnical');
			if($this->view->technical['canWrite']) {
				$context = (new Items_Service_TechnicalDataset())->fileContext(true); $saved = $batchSession->envelopeBatch;
				if(is_array($saved) && ($saved['plan']['ownerid'] ?? null) === $context['owner'] && ($saved['plan']['actorid'] ?? null) === $context['actor']) $this->view->envelopeBatch = $saved;
			}
			if($request->isPost()) {
				$post = (array)$request->getPost();
				if(!is_string($post['csrf'] ?? null) || !hash_equals(Items_Service_TechnicalFiles::csrf(), $post['csrf'])) throw new DomainException('Invalid CSRF token', 403);
				$action = $post['operation'] ?? '';
				if($action === 'bergcold') {
					if(!$this->view->technical['canWrite']) throw new DomainException('Technical access denied', 403);
					if(array_diff(array_keys($post), ['csrf', 'operation', 'required_cooling_kW', 'water_outlet_degC', 'ambient_degC'])) throw new InvalidArgumentException('Invalid sizing fields');
					$this->view->bergcoldInputs = array_intersect_key($post, array_flip(['required_cooling_kW', 'water_outlet_degC', 'ambient_degC']));
					$this->view->bergcoldComparison = (new Items_Service_BergcoldAttributes())->compare($this->view->bergcoldInputs);
				} elseif($action === 'bergcold_publication') {
					if(!$this->view->technical['canWrite']) throw new DomainException('Technical access denied', 403);
					if(array_diff(array_keys($post), ['csrf', 'operation'])) throw new InvalidArgumentException('Invalid publication fields');
					$snapshot = (new Items_Service_BergcoldAttributes())->preparePublication();
					$this->_helper->viewRenderer->setNoRender(true);
					$this->getResponse()->setHeader('Content-Type', 'application/json; charset=utf-8', true)->setHeader('Content-Disposition', 'attachment; filename="bergcold-attribute-catalog.json"', true)->setBody(Items_Service_BergcoldSelection::encode($snapshot));
					return;
				} elseif(in_array($action, ['envelope_preview','envelope_create','envelope_activate'], true)) {
					if(!$this->view->technical['canWrite']) throw new DomainException('Technical access denied', 403);
					if(array_diff(array_keys($post), ['csrf','operation','plan_sha256','confirmed'])) throw new InvalidArgumentException('Invalid batch fields');
					$batch = new Items_Service_DanfossEnvelopeBatch();
					if($action === 'envelope_preview') $batchSession->envelopeBatch = ['plan' => $batch->preview()];
					else {
						if(($post['confirmed'] ?? null) !== '1') throw new InvalidArgumentException('Batch confirmation required');
						$state = $this->view->envelopeBatch;
						if(!$state || !is_string($post['plan_sha256'] ?? null) || !hash_equals($state['plan']['sha256'], $post['plan_sha256'])) throw new DomainException('DANFOSS_ENVELOPE_PLAN_CHANGED');
						$operation = $action === 'envelope_create' ? 'create' : 'activate';
						$state[$operation] = $batch->execute($state['plan'], $operation, $state['create']['rows'] ?? []);
						$batchSession->envelopeBatch = $state;
					}
					$this->view->envelopeBatch = $batchSession->envelopeBatch;
				} elseif($action === 'preview' || $action === 'create') {
					if(!is_string($post['filename'] ?? null) || !is_string($post['type'] ?? null)) throw new InvalidArgumentException('Invalid source');
					if($action === 'preview') $this->view->technicalPreview = $service->preview($id, $post['filename'], $post['type']);
					else {
						if(!is_string($post['preview_hash'] ?? null)) throw new InvalidArgumentException('Invalid preview');
						$ref = $service->create($id, $post['filename'], $post['type'], $post['preview_hash']);
						(new Items_Service_TechnicalDataset())->importJson($service->bundle($ref));
					}
				} elseif($action === 'activate') {
					$ref = (new Items_Service_TechnicalSchema())->fileReference((object)['itemid' => $id, 'revision' => $post['revision'] ?? null, 'sha256' => $post['sha256'] ?? null]);
					$service->activate($ref);
				} else throw new InvalidArgumentException('Unknown technical operation');
				$this->view->technical = $service->view($id);
			}
		} catch(DomainException $e) {
			if(preg_match('/^DANFOSS_[A-Z_]+$/D', $e->getMessage())) { $this->getResponse()->setHttpResponseCode(409); $this->view->technicalError = $e->getMessage(); }
			else { $this->getResponse()->setHttpResponseCode($e->getCode() === 405 ? 405 : 403); $this->view->technical = null; $this->view->technicalError = 'ITEMS_TECH_DENIED'; }
		} catch(InvalidArgumentException $e) {
			$this->getResponse()->setHttpResponseCode(422); $this->view->technicalError = 'ITEMS_TECH_INVALID';
		} catch(RuntimeException|Zend_Db_Exception $e) {
			$this->getResponse()->setHttpResponseCode(409); $this->view->technicalError = 'ITEMS_TECH_CONFLICT';
			if($e instanceof RuntimeException && $e->getMessage() === Items_Service_BergcoldAttributes::DISCOVERY_LIMIT) $this->view->technicalError = 'ITEMS_BERGCOLD_DISCOVERY_LIMIT';
		}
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
		$this->view->headScript()->appendFile($this->view->baseUrl() . '/js/shipping.js?v=' . substr(hash_file('sha256', dirname(__DIR__, 4) . '/js/shipping.js'), 0, 12));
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
		];
	}

	// Warehouse names by id; a warehouse that is gone keeps its number.
	private function warehouseTitles(array $ids): array
	{
		$warehouseDb = new Application_Model_DbTable_Warehouse();
		$titles = [];
		foreach(array_unique(array_map('intval', $ids)) as $warehouseId) $titles[$warehouseId] = $warehouseDb->getById($warehouseId)['title'] ?? (string)$warehouseId;
		return $titles;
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

		// An assigned category or series that is no longer offered stays visible as inactive instead of "none".
		foreach(['catid' => 'item', 'seriesid' => 'series'] as $field => $type) {
			$categoryId = (int)($item[$field] ?? 0);
			if($categoryId <= 0 || isset($formData['options'][$field][(string)$categoryId])) continue;
			$category = (new Application_Model_DbTable_Category())->setClientId((int)$item['clientid'])->getById($categoryId);
			if(!$category || $category['type'] !== $type || !empty($category['deleted'])) continue;
			$label = $category['title'] . ' (' . $this->view->translate('ITEMS_CATEGORY_INACTIVE') . ')';
			$formData['form']->addOptions($field, [$categoryId => $label]);
			$formData['options'][$field][(string)$categoryId] = $label;
		}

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
		// No brand or series is stored as NULL.
		foreach(['brandid', 'seriesid'] as $field) if(($values[$field] ?? null) === 0) $values[$field] = null;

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
			'brandid' => [Application_Model_DbTable_Brand::class, true],
			'seriesid' => [Application_Model_DbTable_Category::class, true],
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
			if(!$reference || ($field === 'catid' && ($reference['type'] ?? '') !== 'item') || ($field === 'seriesid' && ($reference['type'] ?? '') !== 'series')) {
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

		if(array_key_exists('lifecycle', $values) && (string)$values['lifecycle'] !== (string)($row['lifecycle'] ?? '')
			&& !in_array($values['lifecycle'], Items_Model_DbTable_Item::LIFECYCLES, true)) {
			throw new InvalidArgumentException('Invalid item lifecycle');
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
		if(array_key_exists('lifecycle', $values) && $values['lifecycle'] !== $oldRow['lifecycle']) {
			(new Items_Model_DbTable_Item())->setClientId((int)$oldRow['clientid'])->logLifecycle([[$id, $oldRow['lifecycle'], $values['lifecycle']]], 'ui');
		}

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

	protected function beforeDeleteTransaction(): void
	{
		(new Application_Model_DbTable_Tag())->lockCatalog('items');
	}

	protected function afterDelete(int $id, array $row): void
	{
		(new Application_Model_DbTable_Tagentity())->setClientId((int)$row['clientid'])->deleteForParent($id, 'items');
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
		$reports = new Items_Service_ImportReport($this);
		if($reports->download()) return;
		if($request->getQuery('format') === 'excel') {
			$this->importWorkbook();
			return;
		}
		$form = new Items_Form_Import();
		$form->addElement('checkbox', 'existing', ['label' => 'ITEMS_IMPORT_EXISTING']);
		if($request->isPost()) {
			$formData = $request->getPost();
			if($form->isValid($formData)) {
				$data = false;
				$validation = new Items_Service_ImportValidation();
				$reports->clear();
				try {
					$data = $form->openCsv();
					$this->view->importResult = (new Items_Model_DbTable_Item())->importCsv($data, $formData['separator'] === 'semicolon' ? ';' : ',', $formData['delimiter'] === 'single' ? "'" : '"', $validation, (bool)$form->getValue('existing'));
				} catch(Items_Service_ImportValidation $e) {
					$reports->show($e);
				} catch(Throwable $e) {
					error_log('Item import failed: '.$e->getMessage());
					$validation->fatal('processing');
					$reports->show($validation);
				} finally {
					if(is_resource($data)) fclose($data);
				}
			} else $form->populate($formData);
		}
		$this->view->form = $form;
		$this->view->messages = $this->_flashMessenger->getMessages();
	}

	protected function importWorkbook(): void
	{
		$this->view->excelImport = true;
		$this->view->form = $form = new Items_Form_WorkbookImport();
		$form->file->setLabel($this->view->translate('FILE'));
		$form->submit->setLabel($this->view->translate('ITEMS_EXCEL_PREVIEW'));
		$this->view->messages = $this->_flashMessenger->getMessages();
		$upload = new Items_Service_WorkbookUpload();
		$request = $this->getRequest();
		if(!$request->isPost()) return;
		$data = $request->getPost();
		$step = $data['step'] ?? 'upload';
		if($step !== 'upload') $form->removeElement('file');
		if(!$form->isValid($data)) { $form->populate($data); return; }
		(new Items_Service_ImportReport($this))->clear();
		try {
			if($step === 'cancel') { $upload->clear(); return; }
			if(!in_array($step, ['upload', 'preview', 'confirm'], true)) throw new InvalidArgumentException('ITEMS_EXCEL_EXPIRED');
			if($step === 'upload') $upload->store($form->upload());
			$confirmed = $step === 'confirm' ? $upload->confirmation(is_string($data['confirmation'] ?? null) ? $data['confirmation'] : '') : null;
			// Confirmation re-reads exactly the reviewed areas; posted selections never widen or change them.
			$selection = $confirmed ? Items_Service_ExcelImport::selection($confirmed['mapping']) : ($step === 'preview' && is_array($data['mapping'] ?? null) ? $data['mapping'] : []);
			$workbook = $upload->read($selection, [Items_Service_WorkbookImport::class, 'known']);
			$this->view->workbook = $workbook;
			$this->view->mapping = $mapping = (new Items_Service_ExcelImport())->mapping($workbook);
			if($step === 'confirm') {
				if($mapping !== $confirmed['mapping']) throw new InvalidArgumentException('ITEMS_EXCEL_CHANGED');
				$result = (new Items_Service_WorkbookImport())->process($workbook, $confirmed['mapping'], $confirmed['fingerprint'], (array)($confirmed['clear'] ?? []), !empty($confirmed['existing']));
				$this->view->workbookResult = $result['summary'];
				$this->view->workbook = null;
				$upload->clear();
			} else {
				$upload->invalidate();
				if(!Items_Service_ExcelImport::resolved($workbook['areas'])) return;
				// Empty price and cost cells clear stored values and unknown SKUs are refused only when chosen for this preview.
				$this->view->workbookExisting = $step === 'preview' && ($data['existing'] ?? '') === '1';
				$result = (new Items_Service_WorkbookImport())->process($workbook, $mapping, null, $step === 'preview' ? (array)($data['clear'] ?? []) : [], $this->view->workbookExisting);
				$upload->preview($mapping, $result);
				$this->view->workbookPreview = $result['summary'];
				$this->view->workbookRounded = $result['rounded'];
				$this->view->workbookChanges = $result['changes'];
				$this->view->workbookNotices = $result['notices'];
				$this->view->workbookClear = $result['clear'];
				$this->view->confirmation = $upload->nonce();
			}
		} catch(Items_Service_ImportValidation $e) {
			$upload->invalidate();
			(new Items_Service_ImportReport($this))->show($e);
		} catch(InvalidArgumentException | DomainException $e) {
			$upload->invalidate();
			$this->view->importError = $e->getMessage();
		} catch(Throwable $e) {
			$upload->invalidate();
			error_log('Workbook import failed: '.$e->getMessage());
			$this->view->importError = 'ITEMS_EXCEL_FAILED';
		}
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
