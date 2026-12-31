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
		$options['manufacturerNames'] = (new Application_Model_DbTable_Manufacturer())->getManufacturers();
		$options['brandNames'] = (new Application_Model_DbTable_Brand())->getSelectOptions();
		// The list names the series of an item also when it is no longer active; filters and choices keep the active ones.
		$options['seriesEntities'] = array_filter($categoryDb->getCategories('series', true), static fn(array $series): bool => (int)$series['deleted'] === 0);
		$ids = [];
		foreach ($list->getItems() as $item) $ids[] = (int)$item->id;
		$options['tagEntities'] = (new Application_Model_DbTable_Tagentity())->getTagEntitiesForParents('items', 'item', $ids);

		// Data quality hints of the item list (not of the item selection): counts of all matches without the check filter and,
		// with the check filter set, the reasons of the shown rows. Purchase prices appear only with the edit permission.
		$toolbar = $this->view->toolbar;
		if ($toolbar->getElement('check') && $this->getRequest()->getActionName() !== 'export') {
			$checks = new Items_Service_ProductChecks();
			$filter = $this->_helper->Params->getParams($toolbar, $options);
			$this->view->checks = $checks->counts($filter) + ['active' => (string)$filter['check']];
			if ((string)$filter['check'] !== '0') {
				$options['checkFlags'] = $checks->flags($ids);
				$options['checkAmounts'] = !empty($this->view->permissions['edit']);
				$options['checkActive'] = (string)$filter['check'];
			}
		}

		// The chip of a link to the items of an import: its time, or that the import is not available (another tenant's).
		$importLog = $toolbar->getElement('importlog') ? (string)$toolbar->getValue('importlog') : '';
		if ($importLog !== '') {
			$items = new Items_Model_DbTable_Item();
			$created = (new Items_Service_ImportLog($items->getAdapter(), $items->getClientId()))->linked($importLog);
			$this->view->options = ['importlog' => [$importLog => $created ? date('d.m.Y H:i', strtotime((string)reset($created))) : 'ITEMS_IMPORTLOG_UNAVAILABLE']] + (array)$this->view->options;
		}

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
		$row = $this->withStock($row);
		$producer = empty($row['producerid']) || !$this->mayViewContacts() ? null : $this->producer($row, (int)$row['producerid']);
		$row['producername'] = $producer ? trim($producer['contactid'] . ' · ' . $producer['name1'] . ' ' . $producer['name2']) : '';
		return $row;
	}

	private function mayViewContacts(): bool
	{
		return (new DEEC_Permission((array)$this->_user))->hasPermission('contacts', 'contact', 'view');
	}

	// The production partner of an item: a contact (not removed) of the contact client of the item's owner, and only where
	// the current tenant searches the same contacts; otherwise nothing is named or accepted.
	private function producer(array $item, int $id): ?array
	{
		$owner = (new Application_Model_DbTable_Client())->fetchRow(['id = ?' => (int)$item['clientid']]);
		$clientId = $owner ? Items_Service_ItemSupplier::contactClient(Application_Model_DbTable_Client::modules($owner->toArray())) : 0;
		if($clientId <= 0 || $clientId !== Items_Service_ItemSupplier::contactClient(Zend_Registry::get('Client'))) return null;
		$db = new Contacts_Model_DbTable_Contact();
		$row = $db->fetchRow($db->select()->from('contact', ['id', 'contactid', 'name1', 'name2'])->where('id = ?', $id)->where('clientid = ?', $clientId)->where('deleted = ?', 0));
		return $row ? $row->toArray() : null;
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
			'attributeSettings' => (new Items_Service_AttributeSettings())->forItem($id),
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
				'downloads' => $this->getSubfolders(BASE_PATH . '/media/' . $mediaPath . '/downloads/'),
			],
			'shopAssignment' => $shopAssignment,
			'codeHints' => Items_Service_ProductCodes::hints($row),
			'shipping' => $shipping,
			'relations' => $this->relationView($id),
			'listPrices' => $this->listPriceView($id),
			'suppliers' => DEEC_Permission::purchasePrices('view') ? (new Items_Service_ItemSupplier())->forItem($id) : null,
			'supplierCurrencies' => (new Application_Model_DbTable_Currency())->getCurrencies(),
			'mayEditSuppliers' => DEEC_Permission::purchasePrices('edit') && $this->mayViewContacts(),
			'supplierTerms' => DEEC_Permission::purchasePrices('view') ? (new Items_Service_SupplierTerms())->forItem($id) : null,
			'termScopes' => DEEC_Permission::purchasePrices('view') ? (new Items_Service_SupplierTerms())->scopes($id) : [],
			'texts' => $this->textView($id),
		];
	}

	protected function getViewAssigns(array $row, $form): array
	{
		return ['listPrices' => $this->listPriceView((int)$row['id'])];
	}

	// Manufacturer list prices only for readers of purchase prices; null hides the section.
	private function listPriceView(int $id): ?array
	{
		return Items_Service_PriceList::allowed('view') ? (new Items_Service_PriceList())->history($id) : null;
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
		$this->view->envelopeBatch = null; $this->view->relationComparison = null; $this->view->relationInputs = []; $this->view->comparableRelations = []; $this->view->similarAvailable = false; $this->view->similarSuggestions = null;
		try {
			if(!in_array($request->getMethod(), ['GET', 'POST'], true)) throw new DomainException('Method not allowed', 405);
			$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if(!$id) throw new InvalidArgumentException('Invalid article');
			$this->view->technical = $service->view($id);
			$batchSession = new Zend_Session_Namespace('ArticleTechnical');
			if($this->view->technical['canWrite']) {
				$context = (new Items_Service_TechnicalDataset())->fileContext(true); $saved = $batchSession->envelopeBatch;
				if(is_array($saved) && ($saved['plan']['ownerid'] ?? null) === $context['owner'] && ($saved['plan']['actorid'] ?? null) === $context['actor']) $this->view->envelopeBatch = $saved;
				$this->view->comparableRelations = $this->comparableRelations($id);
				$this->view->similarAvailable = (new Items_Service_SelectionComparison())->evaluable($id);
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
				} elseif($action === 'relation_comparison') {
					if(!$this->view->technical['canWrite']) throw new DomainException('Technical access denied', 403);
					if(array_diff(array_keys($post), ['csrf', 'operation', 'required_cooling_kW', 'water_outlet_degC', 'ambient_degC'])) throw new InvalidArgumentException('Invalid comparison fields');
					$inputs = array_filter(array_intersect_key($post, array_flip(['required_cooling_kW', 'water_outlet_degC', 'ambient_degC'])), fn($value) => $value !== '');
					if(array_filter($inputs, fn($value) => !is_string($value))) throw new InvalidArgumentException('Invalid comparison fields');
					$this->view->relationInputs = $inputs;
					$related = array_slice(array_keys($this->view->comparableRelations), 0, Items_Service_SelectionComparison::LIMIT);
					// Without an operating point the method's standard rating point applies; a point needs both temperatures.
					if($related) $this->view->relationComparison = (new Items_Service_SelectionComparison())->compare($id, $related, $inputs ? $inputs : null);
				} elseif($action === 'similar_suggestions') {
					if(!$this->view->technical['canWrite']) throw new DomainException('Technical access denied', 403);
					if(array_diff(array_keys($post), ['csrf', 'operation'])) throw new InvalidArgumentException('Invalid suggestion fields');
					// Articles already related to this one are not suggested again; the relation comparison covers them.
					$related = array_merge([], ...array_values(array_map(fn($rows) => array_column($rows, 'relateditemid'), (new Items_Service_ItemRelation())->forItem($id))));
					$this->view->similarSuggestions = (new Items_Service_SelectionComparison())->similar($id, $related);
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

	// Successors, replacements and alternatives of the item by related item ID with their type and state, for the technical
	// comparison; unconfirmed and expired ones are compared too and named so.
	private function comparableRelations(int $id): array
	{
		$related = [];
		foreach((new Items_Service_ItemRelation())->forItem($id, ['successor', 'replacement', 'alternative']) as $type => $rows) foreach($rows as $row) $related[(int)$row['relateditemid']] ??= $row;
		return $related;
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

	// Relations of the item for its relations tab; the types offered for a new relation; the items it follows on; its
	// former and other numbers.
	private function relationView(int $id): array
	{
		$service = new Items_Service_ItemRelation();
		return ['relations' => $service->forItem($id), 'predecessors' => $service->predecessors($id), 'types' => Items_Service_ItemRelation::types(),
			'confirmed' => Items_Service_ItemRelation::CONFIRMED, 'lifecycles' => Items_Model_DbTable_Item::lifecycles(),
			'aliases' => (new Items_Service_ItemAlias())->forItem($id), 'aliasTypes' => Items_Service_ItemAlias::types()];
	}

	// Translations of the website texts for its translations tab: the languages of the tenant's other-language websites with
	// their websites, the stored texts, a website whose own texts are being added (parameter textshop) and the input of a save
	// that failed, so nothing typed is lost. Empty when no website needs a translation.
	private function textView(int $id): array
	{
		$service = new Items_Service_ItemText();
		$languages = $service->languages();
		if(!$languages) return [];
		$session = new Zend_Session_Namespace('ItemTexts');
		$failed = ($session->failed['item'] ?? 0) === $id ? $session->failed : null;
		unset($session->failed);
		$shop = (int)$this->_getParam('textshop', 0);
		return ['languages' => $languages, 'texts' => $service->forItem($id), 'master' => $service->master(), 'failed' => $failed,
			'newshop' => $shop > 0 && array_filter($languages, static fn($websites) => isset($websites[$shop])) ? $shop : 0];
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
		Items_Model_Entity_Item::limitPurchaseForm($formData['form']);
		// The production partner is a contact: without the right to view contacts it is neither named nor chosen.
		if(!$this->mayViewContacts()) $formData['form']->removeElement('producername');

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

		// An assigned category, series or technical product group that is no longer offered stays visible as inactive.
		foreach(['catid' => 'item', 'seriesid' => 'series', 'techgroupid' => 'technical'] as $field => $type) {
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
		// Without the right to edit purchase prices they are never written, also not by a full form post with read-only fields.
		$values = Items_Model_Entity_Item::withoutPurchase($values, 'edit');
		$values = (new Items_Service_ShopAssignment())->normalize($values, $row);
		// The producer search field is never stored: emptied it removes the partner; a typed name without a chosen contact keeps it.
		// Without the right to view contacts the partner stays as it is; a changed one is refused.
		if(!$this->mayViewContacts()) {
			unset($values['producername']);
			if(array_key_exists('producerid', $values) && (string)$values['producerid'] !== (string)($row['producerid'] ?? '')) throw new InvalidArgumentException('Invalid item producer');
			unset($values['producerid']);
		}
		if(array_key_exists('producername', $values) && trim((string)$values['producername']) === '' && !array_key_exists('producerid', $values)) $values['producerid'] = null;
		unset($values['producername']);
		if(array_key_exists('producerid', $values) && in_array($values['producerid'], [0, '', null], true)) $values['producerid'] = null;
		$this->validateReferenceValues($values, $row);
		// No brand or series is stored as NULL, an empty generation as unknown.
		foreach(['brandid', 'seriesid', 'techgroupid'] as $field) if(($values[$field] ?? null) === 0) $values[$field] = null;
		if(array_key_exists('generation', $values)) $values['generation'] = trim((string)$values['generation']) === '' ? null : trim((string)$values['generation']);
		// Purchase and sales approval: empty is not set (allowed), 0 an explicit block, 1 explicitly allowed.
		foreach(['purchaseenabled', 'salesenabled'] as $field) if(array_key_exists($field, $values)) $values[$field] = (string)$values[$field] === '' ? null : (int)$values[$field];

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
			'techgroupid' => [Application_Model_DbTable_Category::class, true],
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
			if(!$reference || ($field === 'catid' && ($reference['type'] ?? '') !== 'item') || ($field === 'seriesid' && ($reference['type'] ?? '') !== 'series') || ($field === 'techgroupid' && ($reference['type'] ?? '') !== 'technical')) {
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

		// Shop title and search engine texts fit their columns (255 characters); longer input is refused, not cut.
		foreach(['shoptitle', 'metatitle', 'metadescription'] as $field) {
			if(array_key_exists($field, $values) && $values[$field] !== null && (!is_string($values[$field]) || mb_strlen($values[$field]) > 255)) {
				throw new InvalidArgumentException('Invalid item text length');
			}
		}

		if(array_key_exists('lifecycle', $values) && (string)$values['lifecycle'] !== (string)($row['lifecycle'] ?? '')
			&& !in_array($values['lifecycle'], Items_Model_DbTable_Item::LIFECYCLES, true)) {
			throw new InvalidArgumentException('Invalid item lifecycle');
		}

		if(array_key_exists('generation', $values) && mb_strlen((string)$values['generation']) > 64) {
			throw new InvalidArgumentException('Invalid item generation');
		}

		foreach(['purchaseenabled', 'salesenabled'] as $field) {
			if(array_key_exists($field, $values) && !in_array($values[$field], [null, '', '0', '1', 0, 1], true)) throw new InvalidArgumentException('Invalid item approval');
		}

		if(isset($values['producerid']) && (string)$values['producerid'] !== (string)($row['producerid'] ?? '')
			&& (!is_int($values['producerid']) || $values['producerid'] <= 0 || !$this->producer($row, $values['producerid']))) {
			throw new InvalidArgumentException('Invalid item producer');
		}
	}

	protected function loadRow(int $id): ?array
	{
		$row = parent::loadRow($id);
		return $row ? Items_Model_Entity_Item::withoutPurchase($row) : $row;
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
			if(in_array((string)($item['lifecycle'] ?? ''), Items_Service_Publication::ENDED_LIFECYCLES, true)) $slugDb->retireSlug('shops', 'item', $id);
			else $slugDb->saveSlug('shops', 'item', 0, 0, $id);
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

			//Get images
			$imagesDb = new Application_Model_DbTable_Media();
			$images = $imagesDb->getMediaByParentID($item['id'], 'items', 'item');

			// The datasheet is a customer document: only attributes that documents show, with the wording of released
			// reference conditions (Items_Service_DocumentAttributes).
			$attributesByGroup = Items_Service_DocumentAttributes::groups((int)$item['id'], new Items_Model_DbTable_Itematrset(), new Items_Model_DbTable_Itematr());

			$this->view->item = $item;
			$this->view->images = $images;
			$this->view->attributesByGroup = $attributesByGroup;
		}
	}

	public function importAction()
	{
		if((new Items_Service_ImportReport($this))->download()) return;
		$format = $this->getRequest()->getQuery('format');
		// Manufacturer price lists also need the edit right for purchase prices.
		if($format === 'pricelist') {
			(new Items_Service_PriceListPage($this))->run();
			$this->view->messages = $this->_flashMessenger->getMessages();
			return;
		}
		// Large manufacturer documents: upload, progress and the takeover of what they say.
		if($format === 'source') {
			(new Items_Service_SourcePage($this))->run();
			$this->view->messages = $this->_flashMessenger->getMessages();
			return;
		}
		$excel = $format === 'excel';
		(new Items_Service_ImportPage($this, $excel ? null : 'item'))->run();
		// After a failed import (possibly of the database) the page shows only the error, without further lookups.
		$this->view->priceListLink = $this->view->importError !== 'ITEMS_EXCEL_FAILED' && Items_Service_PriceList::allowed();
		$this->view->sourceLink = $this->view->importError !== 'ITEMS_EXCEL_FAILED' && Items_Service_Source::allowed();
		// The Excel page also offers the export in the same format to anyone who may view items.
		$this->view->exportCategories = $excel && (new DEEC_Permission($this->_user))->hasPermission('items', 'item', 'view') ? (new Application_Model_DbTable_Category())->getSelectOptions('item') : null;
		$manufacturers = $this->view->exportCategories !== null ? (new Application_Model_DbTable_Manufacturer())->getSelectOptions() : [];
		natcasesort($manufacturers);
		$this->view->exportManufacturers = $manufacturers;
		$this->view->messages = $this->_flashMessenger->getMessages();
	}

	// The product data export of the Excel import page or of a selection of the item list (scope ids or filter) as a private
	// download; a refusal returns to the page of the request with its reason.
	public function productexportAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		if(!$request->isPost()) { $this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true); return; }
		$items = new Items_Model_DbTable_Item();
		$export = new Items_Service_ProductExport($items->getAdapter(), $items->getClientId());
		$scope = $request->getPost('scope');
		$list = in_array($scope, ['ids', 'filter'], true);
		$stream = fopen('php://temp/maxmemory:16777216', 'w+');
		try {
			$format = (string)$request->getPost('format', '');
			$selection = null;
			if($list) {
				$value = $request->getPost($scope, []);
				if(!is_array($value)) throw new InvalidArgumentException('ITEMS_EXPORT_SELECTION_INVALID');
				$limit = $export->selectionLimit($format);
				try { $selection = (new Items_Service_ItemSelection())->resolve([$scope => $value], $limit, true); }
				catch(InvalidArgumentException $e) { throw new InvalidArgumentException($e->getMessage() === 'MESSAGES_ACCESS_DENIED' ? 'MESSAGES_ACCESS_DENIED' : 'ITEMS_EXPORT_SELECTION_INVALID'); }
				if($selection['limited']) throw new InvalidArgumentException(sprintf($this->view->translate('ITEMS_EXPORT_SELECTION_LIMIT'), $selection['total'], $limit));
				$selection = $selection['ids'];
			}
			$plan = $export->plan((string)$request->getPost('profile', ''), $format, $list ? '' : (string)$request->getPost('category', ''), $selection, $list ? '' : (string)$request->getPost('manufacturer', ''));
			$export->write($plan, $stream);
			$bytes = stream_get_contents($stream, -1, 0);
		} catch(InvalidArgumentException $e) {
			$message = $list && $e->getMessage() === 'ITEMS_EXPORT_EMPTY' ? 'ITEMS_EXPORT_SELECTION_EMPTY' : $e->getMessage();
			$this->_flashMessenger->addMessage($export->refused ? sprintf($this->view->translate($message), $export->refused['sku'], $export->refused['column']) : $message);
			return $this->_helper->redirector->gotoUrl($list ? '/items/item/index' : '/items/item/import?format=excel');
		} finally { fclose($stream); }
		// Purchase data and internal notes leave a trace without content.
		if(array_intersect(Items_Service_ProductProfiles::AI_EXCLUDED, array_merge(...array_values($plan['sheets'])))) error_log(sprintf('Product data export: user %d, tenant %d, profile %s, %d items', (int)$this->_user['id'], $items->getClientId(), $plan['profile'], count($plan['ids'])));
		[$extension, $type] = ['xlsx' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], 'csv' => ['zip', 'application/zip'], 'jsonl' => ['jsonl', 'application/x-ndjson; charset=UTF-8']][$plan['format']];
		$name = 'produktdaten-'.$plan['profile'].'-'.date('Y-m-d').'.'.$extension;
		$this->getResponse()->setHeader('Content-Type', $type, true)
			->setHeader('Content-Disposition', 'attachment; filename="'.$name.'"', true)->setHeader('Cache-Control', 'private, no-store', true)
			->setHeader('X-Content-Type-Options', 'nosniff', true)->setHeader('Content-Length', (string)strlen($bytes), true)->setBody($bytes);
	}

	// Bulk change from the item list: step preview plans and returns the changes, step apply writes the confirmed plan.
	// Adds, confirms, withdraws or removes a relation, adds or removes a former or other number, or adds, changes, removes or
	// marks as usual a supplier, or adds, changes or removes a term of its suppliers, of the item from its edit page and
	// returns there; the tab cookie the page set when the relations tab was opened keeps that tab open.
	public function relationAction()
	{
		$request = $this->getRequest();
		if(!$request->isPost()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if(!$id) throw new Zend_Controller_Action_Exception('Not found', 404);
		$service = new Items_Service_ItemRelation();
		$post = fn(string $name): string => is_string($value = $request->getPost($name, '')) ? $value : '';
		$relationId = (int)$post('relation');
		$aliasId = (int)$post('alias');
		$supplierId = (int)$post('supplier');
		try {
			$suppliers = new Items_Service_ItemSupplier();
			if($supplierId && $suppliers->itemOf($supplierId) !== $id) throw new DomainException('ITEMS_SUPPLIER_NOT_FOUND');
			if($relationId && $service->itemOf($relationId) !== $id) throw new DomainException('ITEMS_RELATION_NOT_FOUND');
			$aliases = new Items_Service_ItemAlias();
			if($aliasId && $aliases->itemOf($aliasId) !== $id) throw new DomainException('ITEMS_ALIAS_NOT_FOUND');
			switch($post('step')) {
				case 'aliasadd':
					$aliases->add($id, $post('aliastype'), $post('value'), $post('validfrom'), $post('validuntil'), $post('source'));
					break;
				case 'aliasremove':
					$aliases->remove($aliasId);
					break;
				case 'supplieradd':
					$suppliers->add($id, $request->getPost());
					break;
				case 'supplierupdate':
					$suppliers->update($supplierId, $request->getPost());
					break;
				case 'supplierremove':
					$suppliers->remove($supplierId);
					break;
				case 'supplierdefault':
					$suppliers->makeDefault($supplierId);
					break;
				case 'termsadd':
					(new Items_Service_SupplierTerms())->add($id, $request->getPost());
					break;
				case 'termsupdate':
					(new Items_Service_SupplierTerms())->change($id, (int)$post('terms'), $request->getPost());
					break;
				case 'termsremove':
					(new Items_Service_SupplierTerms())->remove($id, (int)$post('terms'));
					break;
				case 'add':
					if((int)$post('relateditemid') <= 0) throw new DomainException('ITEMS_RELATION_PICK');
					$service->add($id, (int)$post('relateditemid'), $post('type'), $post('validfrom'), $post('validuntil'), $post('note'));
					break;
				case 'confirm':
				case 'withdraw':
					$service->confirm($relationId, $post('step') === 'confirm');
					break;
				case 'remove':
					$service->remove($relationId);
					break;
				default:
					throw new InvalidArgumentException('ITEMS_RELATION_INVALID');
			}
			$this->_flashMessenger->addMessage('MESSAGES_SAVED');
		} catch(InvalidArgumentException $e) {
			if($e->getMessage() === 'MESSAGES_ACCESS_DENIED') throw new Zend_Controller_Action_Exception('Forbidden', 403);
			$this->_flashMessenger->addMessage(preg_match('/^ITEMS_(ALIAS|SUPPLIER|TERMS)_/', $e->getMessage()) ? $e->getMessage() : 'ITEMS_RELATION_INVALID');
		} catch(DomainException $e) {
			$this->_flashMessenger->addMessage(preg_match('/^ITEMS_(RELATION|ALIAS|SUPPLIER|TERMS)_/', $e->getMessage()) ? $e->getMessage() : 'ITEMS_RELATION_INVALID');
		}
		return $this->_helper->redirector->gotoSimple('edit', 'item', 'items', ['id' => $id]);
	}

	// Saves one comparison or visibility field (attrkey, visibility, datatype) of an attribute, the level of a group, or
	// (op=title) a title in a further language of an attribute's key or a group's title, of the item from its edit page, one field per request like the item's auto-save and under its record lock. The answer
	// describes the attribute, or the group with its attributes, per channel in words.
	public function attributeAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		if(!$request->isPost()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$row = $id ? $this->getDb()->getById($id) : null;
		if(!$row) return $this->_helper->json(['ok' => false, 'message' => 'not_found']);
		$lock = $this->_helper->Access->lock($id, $this->_user['id'], $row['locked'] ?? 0, $row['lockedtime'] ?? null, $this->getDb());
		if(is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
		$post = fn(string $name): string => is_string($value = $request->getPost($name, '')) ? $value : '';
		$settings = new Items_Service_AttributeSettings();
		try {
			// A title in a further language (VM-187): of the attribute's key or the group's title, for the whole tenant.
			if($post('op') === 'title') {
				$kind = (int)$post('group') > 0 ? 'group' : 'attribute';
				return $this->_helper->json(['ok' => true, 'titles' => (new Items_Service_AttributeTitles())->save($id, $kind, (int)$post($kind), $post('language'), $post('value'))]);
			}
			if((int)$post('group') > 0) return $this->_helper->json(['ok' => true, 'group' => $settings->setGroup($id, (int)$post('group'), $post('value'))]);
			if($post('op') === 'add') return $this->_helper->json(['ok' => true, 'attribute' => $settings->addFromTemplate($id, (int)$post('line'), $post('value'))]);
			return $this->_helper->json(['ok' => true, 'attribute' => $settings->setAttribute($id, (int)$post('attribute'), $post('field'), $post('value'))]);
		} catch(DomainException $e) {
			if($e->getMessage() === 'MESSAGES_ACCESS_DENIED') throw new Zend_Controller_Action_Exception('Forbidden', 403);
			$message = preg_match('/^ITEMS_(ATTRIBUTE|CONDITION|TEMPLATE)_/', $e->getMessage()) ? $e->getMessage() : 'MESSAGES_INVALID_REQUEST';
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
		}
	}

	// Checks (do=mark) or unchecks (do=unmark) one attribute value of the item (PE-7a), under the item's record lock like the
	// other attribute fields; time and person come from the session. The answer describes the attribute.
	public function reviewAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		if(!$request->isPost()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$row = $id ? $this->getDb()->getById($id) : null;
		if(!$row) return $this->_helper->json(['ok' => false, 'message' => 'not_found']);
		$lock = $this->_helper->Access->lock($id, $this->_user['id'], $row['locked'] ?? 0, $row['lockedtime'] ?? null, $this->getDb());
		if(is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
		$do = $request->getPost('do');
		try {
			if(!in_array($do, ['mark', 'unmark'], true)) throw new DomainException('MESSAGES_INVALID_REQUEST');
			$attribute = (new Items_Service_AttributeSettings())->review($id, (int)$request->getPost('attrid'), $do === 'mark');
			return $this->_helper->json(['ok' => true, 'message' => '', 'attribute' => array_intersect_key($attribute, array_flip(['id', 'reviewState', 'reviewedAt', 'reviewedAtText', 'reviewedBy', 'sourceKind', 'sourceLabel']))]);
		} catch(DomainException $e) {
			if($e->getMessage() === 'MESSAGES_ACCESS_DENIED') throw new Zend_Controller_Action_Exception('Forbidden', 403);
			$message = str_starts_with($e->getMessage(), 'ITEMS_ATTRIBUTE_') ? $e->getMessage() : 'MESSAGES_INVALID_REQUEST';
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
		}
	}

	// Reference conditions of the tenant (PD-02 P3): GET lists them with their kinds; POST creates, changes, revises, marks
	// public or internal (E-5), words in further languages (VM-93) or removes one, previews a switch of values to a later
	// revision or performs it. Parameters come as parameters[name], translations as texts[language][title|basis].
	public function conditionAction()
	{
		$request = $this->getRequest();
		$conditions = new Items_Service_AttributeConditions();
		// The page itself is rendered on the server; its requests get JSON.
		if(!$request->isPost() && !$request->isXmlHttpRequest()) {
			try {
				$this->view->conditions = $conditions->all();
				$this->view->kinds = $conditions->kinds();
				$this->view->languages = $conditions->languages();
			} catch(DomainException $e) {
				throw new Zend_Controller_Action_Exception('Forbidden', 403);
			}
			return;
		}
		$this->disableView();
		$post = fn(string $name): string => is_string($value = $request->getPost($name, '')) ? $value : '';
		$input = fn(): array => ['kind' => $post('kind'), 'title' => $post('title'), 'basis' => $post('basis'), 'conditionkey' => $post('conditionkey'),
			'parameters' => array_filter((array)$request->getPost('parameters', []), 'is_string')] + ($request->getPost('texts') === null ? [] : ['texts' => $request->getPost('texts')]);
		try {
			if(!$request->isPost()) return $this->_helper->json(['ok' => true, 'conditions' => $conditions->all(), 'kinds' => $conditions->kinds()]);
			$id = (int)$post('id');
			switch($post('op')) {
				case 'create': return $this->_helper->json(['ok' => true, 'condition' => $conditions->create($input())]);
				case 'update': return $this->_helper->json(['ok' => true, 'condition' => $conditions->update($id, $input())]);
				case 'revise': return $this->_helper->json(['ok' => true, 'condition' => $conditions->revise($id, $input())]);
				case 'publish':
					if(!in_array($post('published'), ['0', '1'], true)) throw new DomainException('MESSAGES_INVALID_REQUEST');
					return $this->_helper->json(['ok' => true, 'condition' => $conditions->publish($id, $post('published') === '1')]);
				case 'texts': return $this->_helper->json(['ok' => true, 'condition' => $conditions->translate($id, $request->getPost('texts', []))]);
				case 'remove': $conditions->remove($id); return $this->_helper->json(['ok' => true]);
				case 'preview': return $this->_helper->json(['ok' => true, 'preview' => $conditions->switchPreview($id, (int)$post('to'))]);
				case 'switch': return $this->_helper->json(['ok' => true, 'switched' => $conditions->switchValues($id, (int)$post('to'), (int)$post('expected'))]);
			}
			throw new DomainException('MESSAGES_INVALID_REQUEST');
		} catch(DomainException $e) {
			if($e->getMessage() === 'MESSAGES_ACCESS_DENIED') throw new Zend_Controller_Action_Exception('Forbidden', 403);
			$message = str_starts_with($e->getMessage(), 'ITEMS_CONDITION_') ? $e->getMessage() : 'MESSAGES_INVALID_REQUEST';
			$this->getResponse()->setHttpResponseCode(422);
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
		}
	}

	// Units for numbers stored without one (PIM-132 K3a): GET lists the display texts of the tenant's numbers without unit
	// with the unit each names, if any; POST op=confirm gives that unit to the numbers of one display text (?uom), a step
	// of at most 500. The unit is worked out on the server from the text, never taken from the request.
	public function unitsAction()
	{
		$request = $this->getRequest();
		$suggestions = new Items_Service_AttributeUnitSuggestions();
		// The page itself is rendered on the server; its requests get JSON.
		if(!$request->isPost() && !$request->isXmlHttpRequest()) {
			try {
				$this->view->groups = $suggestions->overview();
			} catch(DomainException $e) {
				throw new Zend_Controller_Action_Exception('Forbidden', 403);
			}
			return;
		}
		$this->disableView();
		try {
			if(!$request->isPost()) return $this->_helper->json(['ok' => true, 'groups' => $suggestions->overview()]);
			$uom = $request->getPost('uom', '');
			if($request->getPost('op') !== 'confirm' || !is_string($uom)) throw new DomainException('MESSAGES_INVALID_REQUEST');
			return $this->_helper->json(['ok' => true, 'result' => $suggestions->confirm($uom)]);
		} catch(DomainException $e) {
			if($e->getMessage() === 'MESSAGES_ACCESS_DENIED') throw new Zend_Controller_Action_Exception('Forbidden', 403);
			$message = $e->getMessage() === 'ITEMS_ATTRIBUTE_UNIT_NO_SUGGESTION' ? $e->getMessage() : 'MESSAGES_INVALID_REQUEST';
			$this->getResponse()->setHttpResponseCode(422);
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
		}
	}

	// Attribute template of a technical product group (PD-02 P4): GET gives the template of ?group with its lines and
	// choices; POST saves (op save, line 0 adds) or removes (op remove) a line. Lines come as line[field], choices of a
	// choice attribute as line[allowed][code] = label.
	public function templateAction()
	{
		$request = $this->getRequest();
		$templates = new Items_Service_AttributeTemplates();
		$group = (int)$this->_getParam('group', 0);
		// The page itself is rendered on the server; its requests get JSON.
		if(!$request->isPost() && !$request->isXmlHttpRequest()) {
			try {
				$this->view->template = $templates->forGroup($group);
			} catch(DomainException $e) {
				if($e->getMessage() === 'MESSAGES_ACCESS_DENIED') throw new Zend_Controller_Action_Exception('Forbidden', 403);
				throw new Zend_Controller_Action_Exception('Not found', 404);
			}
			return;
		}
		$this->disableView();
		try {
			if(!$request->isPost()) return $this->_helper->json(['ok' => true, 'template' => $templates->forGroup($group)]);
			$line = (int)$request->getPost('line', 0);
			switch($request->getPost('op')) {
				case 'save': return $this->_helper->json(['ok' => true, 'line' => $templates->saveLine($group, $line, (array)$request->getPost('fields', []))]);
				case 'remove': $templates->removeLine($group, $line); return $this->_helper->json(['ok' => true]);
			}
			throw new DomainException('MESSAGES_INVALID_REQUEST');
		} catch(DomainException $e) {
			if($e->getMessage() === 'MESSAGES_ACCESS_DENIED') throw new Zend_Controller_Action_Exception('Forbidden', 403);
			$message = preg_match('/^ITEMS_(ATTRIBUTE|CONDITION|TEMPLATE)_/', $e->getMessage()) ? $e->getMessage() : 'MESSAGES_INVALID_REQUEST';
			$this->getResponse()->setHttpResponseCode(422);
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
		}
	}

	// Saves the website texts of one language of the item, or of one website of it, from its translations tab and returns to
	// that language there. POST only; the CSRF plugin checks the token. A failed save keeps the input for the next page view.
	// Like the item's auto-save it is refused while another user holds the item, and otherwise takes the item lock.
	public function textsAction()
	{
		$request = $this->getRequest();
		if(!$request->isPost()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$row = $id ? $this->getDb()->getById($id) : null;
		if(!$row) throw new Zend_Controller_Action_Exception('Not found', 404);
		$this->_helper->Access->lock($id, $this->_user['id'], $row['locked'] ?? 0, $row['lockedtime'] ?? null, $this->getDb());
		$language = $request->getPost('language', '');
		$shopId = $request->getPost('shopid', '0');
		$values = array_filter(array_intersect_key((array)$request->getPost(), array_flip(Items_Service_ItemText::FIELDS)), 'is_string');
		$language = is_string($language) ? Items_Service_ItemText::locale($language) : '';
		$shopId = is_string($shopId) && ctype_digit($shopId) ? (int)$shopId : -1;
		try {
			(new Items_Service_ItemText())->save($id, $language, $shopId, $values, (int)$this->_user['id']);
			$this->_flashMessenger->addMessage(['type' => 'success', 'message' => $this->view->translate('ITEMS_TEXTS_SAVED', [Items_Service_ItemText::languageName($language, (string)Zend_Registry::get('DEEC_Translate')->getLocale())])]);
		} catch(DomainException | Items_Service_ImportValueError $e) {
			$message = str_starts_with($e->getMessage(), 'ITEMS_TEXT_') ? $e->getMessage() : 'ITEMS_TEXT_INVALID';
			if($e instanceof Items_Service_ImportValueError && $e->field !== '') $message = $this->view->translate(Items_Service_ItemText::LABELS[$e->field]).': '.$this->view->translate($message, [$e->context['max'] ?? 0]);
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => $this->view->translate($message)]);
			$session = new Zend_Session_Namespace('ItemTexts');
			$session->failed = ['item' => $id, 'language' => $language, 'shopid' => $shopId, 'values' => $values];
		}
		$anchor = preg_match('/^[A-Za-z_]{2,16}$/', $language) ? '#itemtexts-'.$language.($shopId > 0 ? '-'.$shopId : '') : '';
		return $this->_helper->redirector->gotoUrl($this->view->url(['module' => 'items', 'controller' => 'item', 'action' => 'edit', 'id' => $id], null, true).$anchor, ['prependBase' => false]);
	}

	public function bulkeditAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		if(!$request->isPost()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate('MESSAGES_INVALID_REQUEST')]);
		}
		$service = new Items_Service_BulkEdit();
		try {
			if($request->getPost('step') === 'apply') {
				$token = $request->getPost('token', '');
				$result = $service->apply(is_string($token) ? $token : '');
				$message = sprintf($this->view->translate('ITEMS_BULK_DONE'), $result['changed'], $result['variants'], $result['skipped']);
				if($result['created']) $message .= ' ' . sprintf($this->view->translate('ITEMS_BULK_SUPPLIER_CREATED'), $result['created']);
				return $this->_helper->json(['ok' => true] + $result + ['message' => $message]);
			}
			if($request->getPost('step') !== 'preview') throw new InvalidArgumentException('MESSAGES_INVALID_REQUEST');
			$scope = $request->getPost('scope') === 'filter' ? ['filter' => $request->getPost('filter', [])] : ['ids' => $request->getPost('ids', [])];
			if(!is_array(reset($scope))) throw new InvalidArgumentException('ITEMS_BULK_INVALID');
			$changes = $request->getPost('changes', []);
			$preview = $service->preview($scope, is_array($changes) ? $changes : []);
			return $this->_helper->json(['ok' => true] + $this->bulkPreview($service, $preview));
		} catch(DomainException $e) {
			$message = in_array($e->getMessage(), ['ITEMS_BULK_TOO_MANY', 'ITEMS_BULK_EMPTY', 'ITEMS_BULK_EXPIRED', 'ITEMS_BULK_CHANGED'], true) ? $e->getMessage() : 'ITEMS_BULK_FAILED';
			if($message === 'ITEMS_BULK_CHANGED') $this->getResponse()->setHttpResponseCode(409);
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
		} catch(InvalidArgumentException $e) {
			$message = in_array($e->getMessage(), ['MESSAGES_ACCESS_DENIED', 'ITEMS_BULK_INVALID', 'ITEMS_BULK_NOTHING', 'ITEMS_BULK_DATE_INVALID', 'MESSAGES_INVALID_REQUEST'], true) ? $e->getMessage() : 'ITEMS_BULK_INVALID';
			if($message === 'MESSAGES_ACCESS_DENIED') $this->getResponse()->setHttpResponseCode(403);
			return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
		}
	}

	// The preview for the dialog: counts, the first changed and skipped items with readable old and new values.
	private function bulkPreview(Items_Service_BulkEdit $service, array $preview): array
	{
		$plan = $preview['plan'];
		$labels = ['lifecycle' => 'ITEMS_LIFECYCLE', 'discontinuedate' => 'ITEMS_DISCONTINUE_DATE', 'archivepublic' => 'ITEMS_ARCHIVE_PUBLIC', 'brandid' => 'ITEMS_BRAND', 'seriesid' => 'ITEMS_SERIES', 'techgroupid' => 'ITEMS_TECHGROUP', 'purchaseenabled' => 'ITEMS_BULK_PURCHASE_ENABLED', 'salesenabled' => 'ITEMS_BULK_SALES_ENABLED', 'supplier' => 'ITEMS_BULK_SUPPLIER'];
		$lifecycles = Items_Model_DbTable_Item::lifecycles();
		// Supplier contacts of the shown rows by number and name; a contact no longer readable is named as gone.
		$contacts = [];
		if(isset($preview['requested']['supplier'])) {
			$ids = [$preview['requested']['supplier']];
			foreach($plan['changes'] as $fields) if(!empty($fields['supplier'][0])) $ids[] = (int)$fields['supplier'][0];
			$contacts = (new Items_Service_ItemSupplier())->contactLabels($ids);
		}
		$value = function(string $field, $value) use ($service, $lifecycles, $contacts): string {
			if($field === 'supplier') return $value === null ? $this->view->translate('ITEMS_NONE') : ($contacts[(int)$value] ?? $this->view->translate('ITEMS_SUPPLIER_GONE'));
			if(in_array($field, ['purchaseenabled', 'salesenabled'], true)) return $this->view->translate($value === 0 ? 'ITEMS_TRADE_BLOCKED' : 'ITEMS_TRADE_ALLOWED');
			if($value === null) return $this->view->translate('ITEMS_NONE');
			if($field === 'lifecycle') return $this->view->translate($lifecycles[$value] ?? (string)$value);
			if($field === 'discontinuedate') return date('d.m.Y', strtotime((string)$value));
			if($field === 'archivepublic') return $this->view->translate($value ? 'ITEMS_BULK_ARCHIVE_ON' : 'ITEMS_BULK_ARCHIVE_OFF');
			return $service->references($field)[(int)$value] ?? '#'.(int)$value;
		};
		$rows = [];
		foreach(array_slice($plan['changes'], 0, Items_Service_BulkEdit::SHOWN, true) as $id => $fields) {
			$changes = [];
			foreach($fields as $field => [$old, $new]) $changes[] = ['field' => $this->view->translate($labels[$field]), 'old' => $value($field, $old), 'new' => $value($field, $new)];
			$rows[] = ['sku' => $plan['items'][$id][0], 'title' => $plan['items'][$id][1], 'changes' => $changes, 'variants' => count($plan['variants'][$id] ?? [])];
		}
		$skipped = [];
		foreach(array_slice($plan['skipped'], 0, Items_Service_BulkEdit::SHOWN, true) as $id => $reason) {
			$skipped[] = ['sku' => $plan['items'][$id][0], 'title' => $plan['items'][$id][1], 'reason' => $this->view->translate($reason === 'locked' ? 'ITEMS_BULK_SKIPPED_LOCKED' : 'ITEMS_BULK_SKIPPED_VARIANT')];
		}
		$variants = array_sum(array_map('count', $plan['variants']));
		return ['token' => $preview['token'], 'changed' => count($plan['changes']), 'unchanged' => count($plan['unchanged']), 'skipped' => count($plan['skipped']), 'variants' => $variants,
			'rows' => $rows, 'skippedRows' => $skipped, 'summary' => sprintf($this->view->translate('ITEMS_BULK_SUMMARY'), count($plan['changes']), $variants, count($plan['unchanged']), count($plan['skipped']))
			. ($plan['created'] ? ' ' . sprintf($this->view->translate('ITEMS_BULK_SUPPLIER_NEW'), count($plan['created'])) : '')];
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
		// Items a former or other number names exactly are found too, with that number as a hint.
		$aliases = array_column((new Items_Service_ItemAlias())->find($keyword, 10), null, 'itemid');
		$aliasTypes = Items_Service_ItemAlias::types();
		// The tenant that owns the items: a child tenant chooses from its parent's items, like in the item list.
		$items = $itemDb->suggestItems($keyword, (int)$itemDb->getClientId(), 10, array_keys($aliases));
		$labels = Items_Model_DbTable_Item::lifecycles();
		$successors = (new Items_Service_ItemRelation())->successorsOf(array_column($items, 'id'));

		foreach ($items as &$item) {
			$item['subtitle'] .= ' · ' . $this->view->translate('ITEMS_QUANTITY') . ': ' . $item['quantity'];
			// Confirmed successors and replacements are named as a hint, so the user can take the follow-up item instead.
			foreach (['replacement' => 'ITEMS_PICKER_REPLACEMENT', 'successor' => 'ITEMS_PICKER_SUCCESSOR'] as $type => $label) {
				$skus = array_column(array_filter($successors[$item['id']] ?? [], static fn(array $row): bool => $row['type'] === $type), 'sku');
				if ($skus) $item['subtitle'] = $this->view->translate($label, [implode(', ', $skus)]) . ' · ' . $item['subtitle'];
			}
			if (isset($aliases[$item['id']])) {
				$alias = $aliases[$item['id']];
				$hint = $alias['type'] === 'sku' ? $this->view->translate('ITEMS_ALIAS_FORMER', [$alias['value']]) : $this->view->translate($aliasTypes[$alias['type']]) . ' ' . $alias['value'];
				$item['subtitle'] = $hint . ' · ' . $item['subtitle'];
			}
			// An explicit purchase or sales block is named while choosing; the documents refuse a new position themselves.
			foreach (['purchaseblocked' => 'ITEMS_PURCHASE_BLOCKED', 'salesblocked' => 'ITEMS_SALES_BLOCKED'] as $flag => $label) {
				if ($item[$flag]) $item['subtitle'] = $this->view->translate($label) . ' · ' . $item['subtitle'];
			}
			// A status other than active is only a hint while choosing; the item can still be taken over unchanged.
			$variant = Items_Model_DbTable_Item::lifecycleVariant($item['lifecycle']);
			if ($variant === null) continue;
			$item['status'] = $this->view->translate($labels[$item['lifecycle']]);
			$item['statusVariant'] = $variant;
			if ($item['discontinuedate'] !== '') {
				$date = $this->view->translate('ITEMS_DISCONTINUE_DATE') . ' ' . date('d.m.Y', strtotime($item['discontinuedate']));
				$item['subtitle'] = $item['subtitle'] === '' ? $date : $date . ' · ' . $item['subtitle'];
			}
		}
		unset($item);

		return $this->_helper->json([
			'ok' => true,
			'items' => $items,
		]);
	}
}
