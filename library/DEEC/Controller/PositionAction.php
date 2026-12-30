<?php

abstract class DEEC_Controller_PositionAction extends DEEC_Controller_Action
{
	// Items of the positions by id, as getItemForEdit gives them (null when deleted or of another tenant).
	private array $positionItems = [];

	protected function buildIndexView(): void
	{
		$this->disableLayout();

		$params = $this->getPositionParams();
		$this->validatePositionParams($params);

		$parent = $this->getParentDb()->getById(
			$params['parentid']
		);

		if (!$parent) {
			throw new RuntimeException(
				'Position parent was not found'
			);
		}

		$this->beforeBuildPositionIndex(
			$params
		);

		$positionsDb = $this->getPositionDb();

		$positions = $positionsDb->getPositions(
			$params['parentid']
		);

		$positionSets = $this->getPositionSetDb()
			->getPositionSets(
				$params['parentid']
			);

		$locale = Zend_Registry::get(
			'Zend_Locale'
		);

		$uoms = $this->getPositionUoms();
		$taxrates = $this->getPositionTaxrates();

		$currencyHelper = $this->_helper->Currency;
		$currency = $currencyHelper->getCurrency();

		$context = $this->buildPositionIndexContext(
			$params,
			$parent,
			$positions
		);

		$sets = $this->buildPositionSets(
			$positionSets
		);

		if ($params['type'] === 'pos' && count($positionSets)) {
			$calculation = $this->_helper->Calculate->calculate($parent, $positions, $this->getPositionModule(), $params['parent']);
			foreach ($sets as $setId => &$set) {
				$set['subtotal'] = $calculation['sets']['locale'][$setId] ?? $currency->toCurrency(0);
			}
			unset($set);
		}

		$taxes = $this->buildPositionTaxes(
			$parent,
			$positions,
			$taxrates,
			$locale
		);

		$forms = [];
		$childs = [];
		$options = [];
		$addedOptionSkus = [];
		foreach ($positions as $position) {
			$masterId = $this->normalizeMasterId($position->masterid);
			if ($masterId !== null) $addedOptionSkus[$masterId][(string)$position->sku] = true;
		}
		if (!$this->isPositionParentReadonly($parent)) $this->preloadPositionItems($positions);

		foreach ($positions as $position) {
			$positionId = (int)$position->id;

			$masterId = $this->normalizeMasterId(
				$position->masterid
			);

			$price = $this->getPositionDisplayPrice(
				$position,
				$context
			);

			$this->addPositionTax(
				$taxes,
				$parent,
				$position,
				$price
			);

			$this->formatPositionValues(
				$position,
				$price,
				$currencyHelper,
				$currency,
				$locale
			);

			$setField =
				$params['type'] . 'setid';

			$setId = (int)$position->{$setField};

			$form = $this->buildPositionForm(
				$position,
				$uoms,
				$taxrates,
				$positionsDb->getPositionOrderings(
					$params['parentid'],
					$setId,
					$masterId
				),
				$locale,
				$this->isPositionParentReadonly(
					$parent
				)
			);

			// Prices are never converted: a position in another currency than its document only gets a hint.
			$positionCurrency = (string)$position->currency;
			if ($positionCurrency !== '' && (string)$parent['currency'] !== '' && $positionCurrency !== (string)$parent['currency']) {
				$form->setElementData('price', ['info' => trim(($form->getElement('price')['info'] ?? '') . ' ' . $form->translate('POSITIONS_CURRENCY_DIFFERS', [$positionCurrency, (string)$parent['currency']]))]);
			}

			if ($masterId !== null) {
				$childs[$masterId][] = $form;
			} else {
				$forms[$setId][$positionId]['form'] =
					$form;
			}

			$positionOptions = $masterId === null
				? $this->getPositionOptions(
					$position,
					$addedOptionSkus[$positionId] ?? [],
					$currency
				)
				: null;

			if ($positionOptions !== null) {
				$options[$positionId] =
					$positionOptions;
			}
		}

		$this->formatPositionIndexContext(
			$context,
			$currency
		);

		// PIM-132 E-5: at the positions of a customer document that is not issued, how many values of the item the
		// document leaves out because their reference condition is not released (Items_Service_DocumentAttributes).
		$attributesWithheld = [];
		if ($params['type'] === 'pos' && DEEC_Permission::isDocument($this->getPositionModule(), $params['parent']) && !$this->isPositionParentReadonly($parent)) {
			$withheld = Items_Service_DocumentAttributes::withheld(array_map(static fn($position): int => (int)$position->itemid, iterator_to_array($positions)));
			foreach ($positions as $position) if (isset($withheld[(int)$position->itemid])) $attributesWithheld[(int)$position->id] = $withheld[(int)$position->itemid];
		}

		$this->formatPositionParent(
			$parent,
			$taxes,
			$params,
			$currencyHelper,
			$currency
		);

		$this->view->assign([
			'sets' => $sets,
			'parentReadonly' => $this->isPositionParentReadonly($parent),
			'forms' => $forms,
			'childs' => $childs,
			'parent' => $parent,
			'options' => $options,
			'pricerules' => $context['priceRules'] ?? [],
			'calculations' => $context['calculations'] ?? [],
			'configuration' => $context['configuration'] ?? [],
			'attributesWithheld' => $attributesWithheld,
			'toolbar' =>
				$this->getPositionToolbar(),
			'toolbarPositions' =>
				$this->getPositionToolbar(),
		]);
	}

	protected function addPositionTax(
		array &$taxes,
		array $parent,
		$position,
		float $price
	): void {
		if (!empty($parent['taxfree'])) {
			return;
		}

		$taxrateKey = (string)(float)$position->taxrate;

		if (!array_key_exists($taxrateKey, $taxes)) {
			return;
		}

		$taxes[$taxrateKey]['value'] +=
			round($price * (float)$position->quantity, 2)
			* (float)$position->taxrate
			/ 100;
	}

	protected function formatPositionValues(
		$position,
		float $price,
		$currencyHelper,
		$currency,
		$locale
	): void {
		$currencyHelper->setCurrency(
			$currency,
			$position->currency,
			'USE_SYMBOL'
		);

		$position->total = $currency->toCurrency(
			round($price * (float)$position->quantity, 2)
		);

		$currencyHelper->setCurrency(
			$currency,
			$position->currency,
			'NO_SYMBOL'
		);

		$position->price = $currency->toCurrency(
			$position->price,
			['precision' => round($position->price, 2) == $position->price ? 2 : 4]
		);

		$position->quantity =
			Zend_Locale_Format::toNumber(
				$position->quantity,
				[
					'precision' => round($position->quantity, 2) == $position->quantity ? 2 : 4,
					'locale' => $locale,
				]
			);
	}

	protected function beforeBuildPositionIndex(array $params): void
	{
	}

	protected function buildPositionIndexContext(
		array $params,
		array $parent,
		$positions
	): array {
		return [];
	}

	protected function isPositionParentReadonly(
		array $parent
	): bool {
		$params = $this->getPositionParams();
		if (DEEC_Permission::isDocument($this->getPositionModule(), $params['parent'])) {
			return DEEC_Permission::isDocumentReadonly($this->getPositionModule(), $params['parent'], $parent);
		}

		return in_array(
			(int)($parent['state'] ?? 0),
			[105, 106],
			true
		);
	}

	protected function getPositionOptions(
		$position,
		array $addedSkus = [],
		$currency = null
	) {
		if ((int)$position->itemid < 1) {
			return null;
		}

		$optionsDb =
			new Items_Model_DbTable_Itemopt();

		$labels = [
			'included' => 'POSITIONS_OPTION_INCLUDED',
			'on_request' => 'POSITIONS_OPTION_ON_REQUEST',
			'unavailable' => 'POSITIONS_OPTION_UNAVAILABLE',
			'added' => 'POSITIONS_OPTION_ADDED',
			'missing' => 'POSITIONS_OPTION_PRICE_MISSING',
		];
		$options = [];
		foreach ($optionsDb->getPositions((int)$position->itemid) as $row) {
			$option = (object)$row->toArray();
			// A missing price is open, not included equipment (only an explicit 0 is).
			$option->state = isset($addedSkus[(string)$option->sku]) && (string)$option->sku !== ''
				? 'added'
				: (Items_Service_OptionRules::priceStatus($option->price) === 'missing' ? 'missing' : Items_Model_DbTable_Itemopt::priceState($option->price));
			$option->canAdd = in_array($option->state, ['priced', 'on_request', 'missing'], true);
			if ($option->state === 'priced' && $currency) {
				// A copy keeps the shared currency format of the position list unchanged.
				$format = clone $currency;
				$this->_helper->Currency->setCurrency($format, (string)($option->currency ?: $position->currency), 'USE_SYMBOL');
				$option->priceLabel = $format->toCurrency((float)$option->price);
			} else {
				$option->priceLabel = $option->state === 'priced' ? (string)$option->price : $this->view->translate($labels[$option->state]);
			}
			$options[] = $option;
		}

		return $options;
	}

	protected function formatPositionIndexContext(
		array &$context,
		$currency
	): void {
		if (empty($context['priceRules'])) {
			return;
		}

		foreach (
			$context['priceRules']
			as $positionId => $rules
		) {
			foreach ($rules as $key => $rule) {
				$context['priceRules']
					[$positionId]
					[$key]
					['amount'] =
						$currency->toCurrency(
							$rule['amount']
						);
			}
		}
	}

	protected function formatPositionParent(
		array &$parent,
		array $taxes,
		array $params,
		$currencyHelper,
		$currency
	): void {
		$currencyHelper->setCurrency(
			$currency,
			$parent['currency'],
			'USE_SYMBOL'
		);

		if (isset($parent['subtotal'])) {
			$parent['subtotal'] =
				$currency->toCurrency(
					$parent['subtotal']
				);
		}

		if (isset($parent['total'])) {
			$parent['total'] =
				$currency->toCurrency(
					$parent['total']
				);
		}

		foreach ($taxes as $rate => $tax) {
			$taxes[$rate]['value'] =
				$currency->toCurrency(
					$tax['value']
				);
		}

		$parent['taxes'] = $taxes;
		$parent['type'] = $params['parent'];
	}

	protected function getPositionToolbar()
	{
		$className =
			$this->getModuleClassPrefix()
			. '_Form_ToolbarPositions';

		if (!class_exists($className)) {
			return null;
		}

		return new $className();
	}

	protected function getPositionModule(): string
	{
		return $this->getRequest()->getModuleName();
	}

	protected function getPositionParams(): array
	{
		return [
			'id' => (int)$this->_getParam('id', 0),
			'parent' => (string)$this->_getParam('parent'),
			'type' => (string)$this->_getParam('type', 'pos'),
			'parentid' => (int)$this->_getParam('parentid'),
			'setid' => (int)$this->_getParam('setid', 0),
			'masterid' => $this->normalizeMasterId(
				$this->_getParam('masterid')
			),
		];
	}

	protected function buildPositionSets(
		$positionSets
	): array {
		if (!count($positionSets)) {
			return [
				0 => [
					'title' => '',
				],
			];
		}

		$sets = in_array($this->getPositionModule(), ['sales', 'purchases', 'processes'], true)
			? [0 => ['title' => '']] : [];

		foreach ($positionSets as $positionSet) {
			$sets[(int)$positionSet->id] = [
				'title' => $positionSet->title,
			];
		}

		return $sets;
	}

	protected function buildPositionTaxes(
		array $parent,
		$positions,
		array $taxrates,
		$locale
	): array {
		if (!empty($parent['taxfree'])) {
			return [
				0 => [
					'value' => 0,
					'title' => 0,
				],
			];
		}

		$taxes = [];

		foreach ($positions as $position) {
			$rate = (string)(float)$position->taxrate;

			if (isset($taxes[$rate])) {
				continue;
			}

			$taxes[$rate] = [
				'value' => 0,
				'title' =>
					Zend_Locale_Format::toNumber(
						$position->taxrate,
						[
							'precision' => 1,
							'locale' => $locale,
						]
					)
					. ' %',
			];
		}

		return $taxes;
	}

	protected function getPositionDisplayPrice(
		$position,
		array $context
	): float {
		$positionId = (int)$position->id;

		$masterId = $this->normalizeMasterId(
			$position->masterid
		);

		$priceRules =
			$context['priceRules'] ?? [];

		$priceRuleMasters =
			$context['priceRuleMasters'] ?? [];

		if (
			$masterId !== null
			&& !empty($priceRuleMasters[$masterId])
			&& isset($priceRules[$masterId])
		) {
			return (float)$this->_helper->PriceRule
				->usePriceRules(
					$priceRules[$masterId],
					$position->price
				);
		}

		if (
			$masterId === null
			&& isset($priceRules[$positionId])
		) {
			return (float)$this->_helper->PriceRule
				->usePriceRules(
					$priceRules[$positionId],
					$position->price
				);
		}

		return (float)$position->price;
	}

	protected function getParentDb(): DEEC_Model_DbTable_Entity
	{
		$params = $this->getPositionParams();
		$className = $this->buildDbTableClass(
			$params['parent']
		);

		if (!class_exists($className)) {
			throw new RuntimeException(
				'Parent DB class not found: ' . $className
			);
		}

		$db = new $className();

		if (!$db instanceof DEEC_Model_DbTable_Entity) {
			throw new RuntimeException(
				$className
				. ' must extend DEEC_Model_DbTable_Entity'
			);
		}

		return $db;
	}

	protected function getPositionDb(): DEEC_Model_DbTable_Position
	{
		$params = $this->getPositionParams();
		$className = $this->buildDbTableClass(
			$params['parent'] . $params['type']
		);

		$db = new $className();

		if (!$db instanceof DEEC_Model_DbTable_Position) {
			throw new RuntimeException(
				$className
				. ' must extend DEEC_Model_DbTable_Position'
			);
		}

		return $db;
	}

	protected function getPositionSetDb(): DEEC_Model_DbTable_Entity
	{
		$params = $this->getPositionParams();
		$className = $this->buildDbTableClass(
			$params['parent']
			. $params['type']
			. 'set'
		);

		if (!class_exists($className)) {
			throw new RuntimeException(
				'Position set DB class not found: '
				. $className
			);
		}

		$db = new $className();

		if (!$db instanceof DEEC_Model_DbTable_Entity) {
			throw new RuntimeException(
				$className
				. ' must extend DEEC_Model_DbTable_Entity'
			);
		}

		return $db;
	}

	protected function buildDbTableClass(
		string $name
	): string {
		return ucfirst($this->getPositionModule())
			. '_Model_DbTable_'
			. ucfirst($name);
	}

	protected function getPositionFormClass(): string
	{
		$params = $this->getPositionParams();

		return ucfirst($this->getPositionModule())
			. '_Form_'
			. ucfirst(
				$params['parent']
				. $params['type']
			);
	}

	protected function createPositionForm(): DEEC_Form
	{
		$className = $this->getPositionFormClass();
		$form = new $className();

		if (!$form instanceof DEEC_Form) {
			throw new RuntimeException(
				$className
				. ' must extend DEEC_Form'
			);
		}

		return $form;
	}

	protected function getPositionUoms(): array
	{
		$uomDb = new Application_Model_DbTable_Uom();

		return $uomDb->getUoms();
	}

	protected function getPositionTaxrates(): array
	{
		$taxrateDb = new Application_Model_DbTable_Taxrate();

		return $taxrateDb->getTaxrates();
	}

	protected function getPrimaryPositionTaxrate(): array
	{
		$taxrateDb = new Application_Model_DbTable_Taxrate();

		return $taxrateDb->getPrimaryTaxrate();
	}

	protected function buildPositionTaxrateOptions(array $taxrates, $locale): array {
		$options = [];

		foreach ($taxrates as $id => $rate) {
			$options[$id] =
				Zend_Locale_Format::toNumber(
					$rate,
					[
						'precision' => 1,
						'locale' => $locale,
					]
				)
				. ' %';
		}

		return $options;
	}

	protected function buildPositionForm(
		$position,
		array $uoms,
		array $taxrates,
		array $orderingOptions,
		$locale,
		bool $readonly = false
	): DEEC_Form {
		$form = $this->createPositionForm();

		$form->setValues(
			$position->toArray()
		);

		$form->addOptions(
			'uom',
			$uoms,
			'replace'
		);

		if ($position->uom !== '') {
			$uomId = array_search(
				$position->uom,
				$uoms,
				true
			);

			if ($uomId !== false) {
				$form->setValue(
					'uom',
					$uomId
				);
			}
		}

		$form->addOptions(
			'ordering',
			$orderingOptions,
			'replace'
		);

		$form->addOptions(
			'taxrate',
			$this->buildPositionTaxrateOptions(
				$taxrates,
				$locale
			),
			'replace'
		);

		$taxrateId = array_search(
			$position->taxrate,
			$taxrates,
			true
		);

		if ($taxrateId !== false) {
			$form->setValue(
				'taxrate',
				$taxrateId
			);
		}

		// A draft position whose item is blocked for this direction or has a product status other than active, e.g. after a
		// copy or conversion, names it as a hint; the position stays unchanged.
		if (!$readonly && (int)$position->itemid > 0 && $this->getTradeDirection() !== null) {
			$item = $this->getPositionItem((int)$position->itemid);
			if ($item && (string)$item['sku'] === (string)$position->sku) {
				$hints = [];
				if ($this->isTradeBlocked($item)) $hints[] = $form->translate($this->getPositionModule() === 'purchases' ? 'POSITIONS_PURCHASE_BLOCKED_HINT' : ((string)$this->_getParam('parent') === 'creditnote' ? 'POSITIONS_CREDITNOTE_BLOCKED_HINT' : 'POSITIONS_SALES_BLOCKED_HINT'));
				if (in_array($item['lifecycle'] ?? 'active', ['in_development', 'phasing_out', 'discontinued', 'archived'], true)) $hints[] = $form->translate('POSITIONS_LIFECYCLE_HINT_' . strtoupper($item['lifecycle']));
				if ($hints) $form->setElementData('title', ['info' => implode(' ', $hints)]);
			}
		}

		if ($readonly) {
			$form->setMode('readonly');
		}

		return $form;
	}

	protected function normalizeMasterId($masterId): ?int
	{
		$masterId = (int)$masterId;

		return $masterId > 0
			? $masterId
			: null;
	}

	protected function preparePositionEditValues(array $values, array $post, array $uoms, array $taxrates, $locale): array {
		if (
			isset($values['taxrate'])
			&& $values['taxrate'] != 0
		) {
			$values['taxrate'] =
				$taxrates[$values['taxrate']] ?? 0;
		}

		foreach (['price', 'quantity', 'priceruleamount'] as $element) {
			if (isset($values[$element])) {
				$values[$element] = Zend_Locale_Format::getNumber($post[$element], ['locale' => $locale]);
			}
		}

		if (
			isset($values['uom'])
			&& $values['uom'] != 0
		) {
			$values['uom'] =
				$uoms[$values['uom']] ?? '';
		}

		return $values;
	}

	public function addAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isPost()) {
			return $this->sendPositionError(
				'Invalid request method'
			);
		}

		$params = $this->getPositionParams();
		$this->validatePositionParams($params);

		$parent = $this->getParentDb()->getById(
			$params['parentid']
		);

		if (!$parent) {
			return $this->sendPositionError(
				'Parent was not found'
			);
		}

		// Prices are never converted: an item or option priced in another currency than the document is not taken over.
		[$name, $currency] = $this->getNewPositionCurrency();
		if ($currency !== '' && (string)$parent['currency'] !== '' && $currency !== (string)$parent['currency']) {
			return $this->_helper->json(['ok' => false, 'message' => 'POSITIONS_CURRENCY_BLOCKED', 'detail' => $this->view->translate('POSITIONS_CURRENCY_BLOCKED', [$name, $currency, (string)$parent['currency']])]);
		}
		// An item explicitly blocked for purchase or sale, also as the article of an option, is not taken up as a new position
		// of that direction; copies and conversions keep it and show the block in the draft. A credit note takes back what
		// was sold and accepts such an item; a document made from it leaves the item out (DocumentAction::generateAction).
		$itemId = (int)$this->_getParam('itemid', 0);
		if ($itemId < 1 && (int)$this->_getParam('optionid', 0) > 0) $itemId = (int)((new Items_Model_DbTable_Itemopt())->getById((int)$this->_getParam('optionid', 0))['itemid'] ?? 0);
		$item = $itemId > 0 ? (new Items_Model_DbTable_Item())->getItemForEdit($itemId) : null;
		if ($item && $params['parent'] !== 'creditnote' && $this->isTradeBlocked($item)) {
			$key = $this->getPositionModule() === 'purchases' ? 'POSITIONS_PURCHASE_BLOCKED' : 'POSITIONS_SALES_BLOCKED';
			return $this->_helper->json(['ok' => false, 'message' => $key, 'detail' => $this->view->translate($key, [(string)$item['title']])]);
		}

		$adapter = $this->getParentDb()->getAdapter();
		$adapter->beginTransaction();
		try {
			$parent = $this->lockPositionParent($params);
			$this->validatePositionAssignment($params);
			$before = $this->getPositionSnapshot($params);
			$this->preparePositionAdd($params, $before);
			$data = $this->getNewPositionData($params, $parent);
			$id = $this->getPositionDb()->addPosition($data);
			$this->validatePositionChange($params, $before);
			$this->afterPositionAdd($id, $data, $params, $parent);
			$this->calculateAndReloadPositions($params);
			$adapter->commit();
		} catch (DEEC_Position_ConflictException $exception) {
			$adapter->rollBack();
			return $this->sendPositionConflict($exception);
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendPositionError('save_failed');
		}

		return $this->sendSaveResponse($id);
	}

	// Purchase documents check the purchase approval of an item, sales documents and processes its sales approval.
	protected function isTradeBlocked(array $item): bool
	{
		$direction = $this->getTradeDirection();
		return $direction !== null && Items_Model_Entity_Item::tradeBlocked($item, $direction);
	}

	private function getTradeDirection(): ?string
	{
		return ['purchases' => 'purchase', 'sales' => 'sales', 'processes' => 'sales'][$this->getPositionModule()] ?? null;
	}

	// The hints of a draft list read the items of all its positions with one query instead of one per position (VM-47).
	private function preloadPositionItems(iterable $positions): void
	{
		$ids = [];
		foreach ($positions as $position) if ((int)$position->itemid > 0) $ids[(int)$position->itemid] = null;
		if (!$ids) return;
		$itemDb = new Items_Model_DbTable_Item();
		$adapter = $itemDb->getAdapter();
		$rows = $itemDb->fetchAll([$adapter->quoteInto('id IN (?)', array_keys($ids)), $adapter->quoteInto('clientid = ?', $itemDb->getClientId()), $adapter->quoteInto('deleted = ?', 0)]);
		foreach ($rows as $row) $ids[(int)$row->id] = $row->toArray();
		$this->positionItems = $ids + $this->positionItems;
	}

	// The item of a position, from the preloaded list or, for a single form, loaded alone.
	protected function getPositionItem(int $id): ?array
	{
		if (!array_key_exists($id, $this->positionItems)) $this->positionItems[$id] = (new Items_Model_DbTable_Item())->getItemForEdit($id);
		return $this->positionItems[$id];
	}

	// Name and price currency of the item or option to be added; an empty currency is that of the document.
	protected function getNewPositionCurrency(): array
	{
		$itemId = (int)$this->_getParam('itemid', 0);
		$optionId = (int)$this->_getParam('optionid', 0);
		$row = $itemId > 0 ? (new Items_Model_DbTable_Item())->getItemForEdit($itemId) : ($optionId > 0 ? (new Items_Model_DbTable_Itemopt())->getById($optionId) : null);
		return $row ? [(string)$row['title'], (string)($row['currency'] ?? '')] : ['', ''];
	}

	protected function getNewPositionData(
		array $params,
		array $parent
	): array {
		$taxrate = $this->getPrimaryPositionTaxrate();

		$uomDb = new Application_Model_DbTable_Uom();
		$defaultUom = $uomDb->getDefault();

		$data = [
			'parentid' => $params['parentid'],
			$params['type'] . 'setid' => $params['setid'],
			'masterid' => $params['masterid'],
			'itemid' => 0,
			'sku' => '',
			'title' => '',
			'image' => '',
			'description' => '',
			'cost' => null,
			'price' => 0,
			'taxrate' => $taxrate['rate'],
			'quantity' => 1,
			'total' => 0,
			'currency' => $parent['currency'],
			'uom' => $defaultUom ? (string)$defaultUom['title'] : '',
		];

		$itemId = (int)$this->_getParam(
			'itemid',
			0
		);

		if ($itemId > 0) {
			$itemDb = new Items_Model_DbTable_Item();
			$item = $itemDb->getItemForEdit($itemId);

			if (!$item) {
				return $data;
			}

			$taxrates = $this->getPositionTaxrates();
			$uoms = $this->getPositionUoms();

			$data['itemid'] = (int)$item['id'];
			$data['sku'] = (string)$item['sku'];
			$data['title'] = (string)$item['title'];
			$data['description'] = (string)$item['description'];
			$data['cost'] = $item['cost'] !== null
				? (float)$item['cost']
				: null;
			$data['price'] = (float)$item['price'];
			$data['currency'] =
				(string)($item['currency'] ?: $parent['currency']);

			$taxId = (int)($item['taxid'] ?? 0);

			if (isset($taxrates[$taxId])) {
				$data['taxrate'] = $taxrates[$taxId];
			}

			$uomId = (int)($item['uomid'] ?? 0);

			if (isset($uoms[$uomId])) {
				$data['uom'] = $uoms[$uomId];
			}

			return $data;
		}

		$optionId = (int)$this->_getParam(
			'optionid',
			0
		);

		if ($optionId < 1) {
			return $data;
		}

		$optionDb = new Items_Model_DbTable_Itemopt();
		$option = $optionDb->getPosition($optionId);

		if (!$option) {
			return $data;
		}

		// Unavailable options cannot be ordered; state markers never become position prices.
		$state = Items_Model_DbTable_Itemopt::priceState($option['price']);
		if ($state === 'unavailable') throw new InvalidArgumentException('Option is not available');

		$data['itemid'] = (int)$option['itemid'];
		$data['sku'] = $option['sku'];
		$data['title'] = $option['title'];
		$data['description'] = $option['description'];
		$data['price'] = $state === 'priced' ? $option['price'] : 0;
		$data['uom'] = $option['uom'];

		return $data;
	}

	protected function afterPositionAdd(
		int $id,
		array $data,
		array $params,
		array $parent
	): void {
	}

	public function editAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isPost()) {
			return $this->sendPositionError(
				'Invalid request method'
			);
		}

		$params = $this->getPositionParams();
		$this->validatePositionParams($params);

		if ($params['id'] < 1) {
			return $this->sendPositionError(
				'Position ID is missing'
			);
		}

		$locale = Zend_Registry::get(
			'Zend_Locale'
		);

		$uoms = $this->getPositionUoms();
		$taxrates = $this->getPositionTaxrates();

		$form = $this->buildPositionFormForRequest(
			$params,
			$uoms,
			$taxrates,
			$locale
		);

		$post = (array)$this->getRequest()->getPost();

		if (!$form->isValidPartial($post)) {
			return $this->_helper->json([
				'ok' => false,
				'errors' => $this->toErrorMessages(
					$form->getErrors(),
					$form
				),
			]);
		}

		$values = $form->getFilteredValuesPartial(
			$post
		);

		$values = $this->preparePositionEditValues(
			$values,
			$post,
			$uoms,
			$taxrates,
			$locale
		);

		$positionDb = $this->getPositionDb();
		$adapter = $positionDb->getAdapter();
		$adapter->beginTransaction();

		try {
			$this->lockPositionParent($params);
			$this->lockPositionRow($params);
			$before = $this->getPositionSnapshot($params);
			$positionDb->updatePosition($params['id'], $values);
			$this->validatePositionChange($params, $before);
			$calculations = $this->calculatePositionsParent($params);
			$this->setSaveCalculation($calculations['locale']);
			$adapter->commit();
		} catch (DEEC_Position_ConflictException $exception) {
			$adapter->rollBack();
			return $this->_helper->json(['ok' => false, 'errors' => array_fill_keys(array_keys($values), [$exception->getMessage()])]);
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendPositionError('save_failed');
		}

		if ($this->affectsPositionCalculation($values)) {
			$this->reloadPositionsAfterSave();
		}

		$row = $positionDb->getPosition($params['id']);
		$changedFields = array_keys($values);

		return $this->sendSaveResponse(
			$params['id'],
			array_intersect_key($row, array_flip($changedFields)),
			DEEC_Display::fromRow($form, $row, $changedFields)
		);
	}

	protected function buildPositionFormForRequest(
		array $params,
		array $uoms,
		array $taxrates,
		$locale
	): DEEC_Form {
		$form = $this->createPositionForm();

		$form->addOptions(
			'uom',
			$uoms,
			'replace'
		);

		$form->addOptions(
			'ordering',
			$this->getPositionDb()
				->getPositionOrderings(
					$params['parentid'],
					$params['setid'],
					$params['masterid']
				),
			'replace'
		);

		$form->addOptions(
			'taxrate',
			$this->buildPositionTaxrateOptions(
				$taxrates,
				$locale
			),
			'replace'
		);

		return $form;
	}

	protected function affectsPositionCalculation(array $values): bool
	{
		return isset($values['price'])
			|| isset($values['quantity'])
			|| isset($values['taxrate'])
			|| isset($values['pricerulemaster']);
	}

	public function sortAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isPost()) {
			return $this->sendSortResponse(
				false,
				'Invalid request method'
			);
		}

		$id = (int)$this->_getParam('id', 0);
		$direction = (string)$this->_getParam(
			'direction',
			''
		);
		$ordering = (int)$this->_getParam(
			'ordering',
			0
		);

		if ($id < 1) {
			return $this->sendSortResponse(
				false,
				'Position ID is missing'
			);
		}

		$positionDb = $this->getPositionDb();

		$adapter = $positionDb->getAdapter();
		$adapter->beginTransaction();
		try {
			$this->lockPositionParent($this->getPositionParams());
			$this->lockPositionRow($this->getPositionParams());
			if ($direction === 'up' || $direction === 'down') {
				$sorted = $positionDb->moveOrdering($id, $direction);
			} elseif ($ordering > 0) {
				$sorted = $positionDb->moveToOrdering($id, $ordering);
			} else {
				$adapter->rollBack();
				return $this->sendSortResponse(false, 'Invalid sort target');
			}
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendSortResponse(false, 'Position could not be sorted');
		}

		return $this->sendSortResponse(
			$sorted,
			$sorted
				? null
				: 'Position could not be sorted'
		);
	}

	protected function sendSortResponse(
		bool $success,
		?string $message = null
	) {
		return $this->_helper->json([
			'ok' => $success,
			'message' => $message,
		]);
	}

	public function copyAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isPost()) {
			return $this->sendPositionError(
				'Invalid request method'
			);
		}

		$params = $this->getPositionParams();

		if ($params['id'] < 1) {
			return $this->sendPositionError(
				'Position ID is missing'
			);
		}

		$positionDb = $this->getPositionDb();

		$adapter = $positionDb->getAdapter();
		$adapter->beginTransaction();
		try {
			$this->lockPositionParent($params);
			$this->lockPositionRow($params);
			$before = $this->getPositionSnapshot($params);
			$newId = $positionDb->copyPosition(
				$params['id'], false
			);
			$this->validatePositionChange($params, $before);

			$this->afterPositionCopy(
				$params['id'],
				$newId,
				$params
			);
			$this->calculateAndReloadPositions($params);
			$adapter->commit();
		} catch (DEEC_Position_ConflictException $exception) {
			$adapter->rollBack();
			return $this->sendPositionConflict($exception);
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendPositionError(
				'copy_failed'
			);
		}

		return $this->sendSaveResponse($newId);
	}

	protected function afterPositionCopy(
		int $oldId,
		int $newId,
		array $params
	): void {
	}

	protected function validatePositionParams(array $params): void
	{
		if (!DEEC_Permission::isPositionContext($this->getPositionModule(), $params['parent'], $params['type'])) throw new InvalidArgumentException('Invalid position context');
		if ($params['parent'] === '') {
			throw new InvalidArgumentException(
				'Position parent is missing'
			);
		}

		if ($params['parentid'] < 1) {
			throw new InvalidArgumentException(
				'Position parent ID is missing'
			);
		}

		if ($params['type'] === '') {
			throw new InvalidArgumentException(
				'Position type is missing'
			);
		}
	}

	protected function calculateAndReloadPositions(array $params): void
	{
		$calculations = $this->calculatePositionsParent($params);

		$this->setSaveCalculation($calculations['locale']);
		$this->reloadPositionsAfterSave();
	}

	protected function lockPositionParent(array $params): array
	{
		$this->validatePositionParams($params);
		foreach (['parentid' => 1, 'id' => 0, 'setid' => 0, 'masterid' => 0] as $field => $minimum) {
			if ($field === 'id' && $this->getRequest()->getActionName() === 'delete') continue;
			$value = $this->_getParam($field, 0);
			if ($field === 'masterid' && ($value === null || $value === '')) continue;
			if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum]]) === false) throw new InvalidArgumentException('Invalid position identifier');
		}
		$parent = $this->getParentDb()->getByIdForUpdate($params['parentid']);
		if (!$parent || $this->isPositionParentReadonly($parent)) {
			throw new RuntimeException('Position parent is not editable');
		}
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		if (!$permission->hasActionPermission($this->getPositionModule(), $params['parent'], 'edit')
			|| !$permission->hasActionPermission($this->getPositionModule(), $params['parent'], $this->getRequest()->getActionName())) {
			throw new RuntimeException('Position access denied');
		}
		return $parent;
	}

	protected function lockPositionRow(array $params): array
	{
		$row = $this->getPositionDb()->getByIdForUpdate($params['id']);
		if (!$row || (int)$row['parentid'] !== $params['parentid']) throw new RuntimeException('Invalid position parent');
		return $row;
	}

	protected function validatePositionAssignment(array $params): void
	{
		if ($params['setid'] > 0) {
			$set = $this->getPositionSetDb()->getByIdForUpdate($params['setid']);
			if (!$set || (int)$set['parentid'] !== $params['parentid']) throw new RuntimeException('Invalid position set');
		}
		if ($params['masterid'] !== null) {
			$master = $this->getPositionDb()->getByIdForUpdate($params['masterid']);
			if (!$master || (int)$master['parentid'] !== $params['parentid'] || !empty($master['masterid'])
				|| (int)$master[$params['type'] . 'setid'] !== $params['setid']) throw new RuntimeException('Invalid position master');
		}
	}

	public function applyAction()
	{
		$this->disableView();
		if (!$this->getRequest()->isPost()) return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		$params = $this->getPositionParams();
		$this->validatePositionParams($params);
		if ($params['type'] !== 'pos' || !in_array($this->getPositionModule(), ['sales', 'purchases', 'processes'], true)) return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		$adapter = $this->getPositionDb()->getAdapter();
		$adapter->beginTransaction();
		try {
			$this->lockPositionParent($params);
			$this->lockPositionRow($params);
			$this->validatePositionAssignment($params);
			$this->getPositionDb()->movePositionToSet($params['id'], $params['setid']);
			$this->calculateAndReloadPositions($params);
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendPositionError('save_failed');
		}
		return $this->sendSaveResponse($params['id']);
	}

	protected function calculatePositionsParent(array $params): array
	{
		return $this->_helper->Calculate(
			$params['parentid'],
			$this->getPositionModule(),
			$params['parent']
		);
	}

	public function deleteAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isPost()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		}

		$user = Zend_Registry::isRegistered('User') ? (array)Zend_Registry::get('User') : [];
		if (!(new DEEC_Permission($user))->hasDeletePermission($this->getRequest())) {
			$this->getResponse()->setHttpResponseCode(403);
			return $this->sendPositionError('MESSAGES_ACCESS_DENIED');
		}

		$data = $this->getRequest()->getPost();

		if (($data['delete'] ?? null) !== 'Yes') {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		}

		$ids = $data['id'] ?? [];

		if (!is_array($ids)) {
			$ids = [$ids];
		}

		if (!$ids) {
			return $this->sendPositionError('Position ID is missing');
		}

		$params = $this->getPositionParams();
		try {
			$this->validatePositionParams($params);
			$value = $this->_getParam('parentid', 0);
			if (is_array($value)) throw new InvalidArgumentException('Invalid position parent');
			self::normalizeDeleteIds($value);
			$ids = self::normalizeDeleteIds($ids);
		} catch (InvalidArgumentException $exception) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		}
		$adapter = $this->getPositionDb()->getAdapter();
		$adapter->beginTransaction();
		try {
			$this->lockPositionParent($params);
			foreach ($ids as $positionId) {
				$row = $this->getPositionDb()->getByIdForUpdate($positionId);
				if (!$row || (int)$row['parentid'] !== $params['parentid']) throw new RuntimeException('Invalid position parent');
			}
			$this->getPositionDb()->deletePositions($ids, false);
			$this->calculateAndReloadPositions($params);
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendPositionError('delete_failed');
		}

		return $this->sendSaveResponse();
	}

	// Positions of the locked parent before a change, for validatePositionChange(); null when no rules apply.
	protected function getPositionSnapshot(array $params): ?array
	{
		return null;
	}

	// Runs inside the add transaction after the parent lock, before the new position is created (e.g. a confirmed replacement).
	protected function preparePositionAdd(array $params, ?array $before): void
	{
	}

	// Rejects a change that adds a hard conflict (DEEC_Position_ConflictException) inside the transaction.
	protected function validatePositionChange(array $params, ?array $before): void
	{
	}

	protected function sendPositionConflict(DEEC_Position_ConflictException $exception)
	{
		return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_POSITION_CONFLICT', 'detail' => $exception->getMessage()]);
	}

	protected function sendPositionError(
		string $message
	) {
		return $this->_helper->json([
			'ok' => false,
			'message' => $message,
		]);
	}
}
