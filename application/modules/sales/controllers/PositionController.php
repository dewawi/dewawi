<?php

class Sales_PositionController extends DEEC_Controller_PositionAction
{
	protected function buildPositionIndexContext(
		array $params,
		array $parent,
		$positions
	): array {
		$priceRules = [];
		$priceRuleMasters = [];

		foreach ($positions as $position) {
			if ($position->masterid) {
				continue;
			}

			$positionId = (int)$position->id;

			$priceRules[$positionId] =
				$this->_helper->PriceRule
					->getPriceRulePositions(
						'sales',
						$params['parent']
							. $params['type'],
						$positionId
					);

			$priceRuleMasters[$positionId] =
				(bool)$position->pricerulemaster;
		}

		$context = [
			'priceRules' => $priceRules,
			'priceRuleMasters' => $priceRuleMasters,
			'calculations' => [],
			'configuration' => $this->getConfigurationNotes($params, $parent, $positions),
		];

		// Purchase price, gross profit and margin of a position only for users who may see purchase prices.
		$this->view->purchasePrices = DEEC_Permission::purchasePrices('view');
		if (!$this->view->purchasePrices) return $context;

		$currencyHelper = $this->_helper->Currency;
		$currency = $currencyHelper->getCurrency();
		$locale = Zend_Registry::get('Zend_Locale');

		foreach ($positions as $position) {
			$positionId = (int)$position->id;
			$costPrice = (float)$position->cost;

			if ($costPrice <= 0) {
				$context['calculations'][$positionId] = null;
				continue;
			}

			$quantity = (float)$position->quantity;

			$revenue =
				$this->getPositionDisplayPrice(
				    $position,
				    $context
				) * $quantity;

			$cost = $costPrice * $quantity;
			$profit = $revenue - $cost;

			$margin = $revenue > 0
				? ($profit / $revenue) * 100
				: null;

			$currencyHelper->setCurrency(
				$currency,
				$position->currency,
				'USE_SYMBOL'
			);

			$context['calculations'][$positionId] = [
				'cost' => $currency->toCurrency($cost),
				'profit' => $currency->toCurrency($profit),
				'margin' => $margin !== null
				    ? Zend_Locale_Format::toNumber(
				        $margin,
				        [
				            'precision' => 2,
				            'locale' => $locale,
				        ]
				    )
				    : null,
			];
		}

		return $context;
	}

	private array $configurationState = [];
	private array $configurationCurrency = [];
	private bool $specialPriceTaken = false;

	// Open points of each configured main position in an editable document: conflicts, unmet requirements, open prices and
	// options that are no longer available, each with the next step. Contents of chosen packages are not offered again.
	private function getConfigurationNotes(array $params, array $parent, $positions): array
	{
		if (!$this->isConfigured($params) || $this->isPositionParentReadonly($parent)) return [];
		$this->configurationState = Sales_Service_PositionConfiguration::forCurrentClient()->evaluate($positions);
		$translate = $this->configurationTranslator();
		$notes = [];
		$this->view->equipment = [];
		foreach ($this->configurationState as $masterId => $state) {
			$this->view->equipment[$masterId] = $this->getEquipmentOverview($state);
			$name = static fn(string $code): string => trim((string)($state['options'][$code]['title'] ?? '')) !== '' ? trim((string)$state['options'][$code]['title']).' ('.$code.')' : $code;
			foreach ($state['conflicts'] as $conflict) $notes[$masterId][] = Sales_Service_PositionConfiguration::describe($conflict + ['state' => $state], $translate);
			foreach ($state['missing'] as $missing) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_REQUIRES', [$name($missing['code']), implode($translate('POSITIONS_CONFIGURATION_OR'), array_map($name, $missing['requires']))]);
			foreach ($state['unknown'] as $code) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_UNKNOWN', [$code]);
			foreach ($state['ambiguous'] as $code) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_AMBIGUOUS', [$code]);
			foreach ($state['open'] as $code) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_PRICE_OPEN', [$name($code)]);
		}
		// Equipment choices of the inquiry a quote was prepared from that are still open, at the machine of the inquiry.
		$equipment = $params['parent'] === 'quote' ? (new DEEC_Document_FinalizeValidator())->inquiryEquipment((int)$params['parentid']) : null;
		$master = $equipment !== null ? Sales_Service_PositionConfiguration::inquiryMaster($positions, $equipment) : null;
		if ($master !== null) {
			$open = Sales_Service_PositionConfiguration::openInquiryChoices($this->configurationState[$master] ?? null, $equipment);
			foreach ($open['required'] as $groups) $notes[$master][] = $translate('POSITIONS_CONFIGURATION_CHOICE_REQUIRED', [implode(', ', $groups)]);
			foreach ($open['supplier'] as $group) $notes[$master][] = $translate('POSITIONS_CONFIGURATION_CHOICE_SUPPLIER', [$group]);
		}
		return $notes;
	}

	// Equipment of a configured main position at a glance: the chosen package with its contents (or an individual
	// configuration), the other chosen options by delivery (factory, accessory delivered separately, service) with their
	// quantities, and for a package the confirmation of a deliberate switch to an individual configuration.
	private function getEquipmentOverview(array $state): array
	{
		$translate = $this->configurationTranslator();
		$title = static fn(string $code): string => trim((string)($state['options'][$code]['title'] ?? '')) !== '' ? trim((string)$state['options'][$code]['title']) : $code;
		$name = static fn(string $code): string => $title($code) !== $code ? $title($code).' ('.$code.')' : $code;
		$overview = ['packages' => [], 'groups' => []];
		foreach ($state['chosen'] as $positionId => $code) {
			$row = $state['positions'][$positionId];
			$contents = array_keys($state['contents'], $code, true);
			if ($contents && !isset($state['conflicts'][$positionId])) {
				$dropped = $name($code).': '.implode(', ', array_map($title, $contents));
				$overview['packages'][] = ['id' => (int)$positionId, 'name' => $name($code), 'contents' => array_map($title, $contents),
					'confirm' => $translate('POSITIONS_EQUIPMENT_SWITCH_CONFIRM', [$name($code), $dropped, $this->formatChange(-$this->rowAmount($row), (string)$row['currency'], [])])];
				continue;
			}
			$quantity = (float)$row['quantity'];
			$label = $quantity != 1.0 ? $translate('POSITIONS_EQUIPMENT_QUANTITY', [Zend_Locale_Format::toNumber($quantity, ['locale' => Zend_Registry::get('Zend_Locale')]), $name($code)]) : $name($code);
			$delivery = (string)($state['options'][$code]['deliverymode'] ?? '');
			$overview['groups'][in_array($delivery, Items_Service_OptionRules::DELIVERY, true) ? $delivery : 'other'][] = $label;
		}
		$overview['mode'] = $overview['packages'] ? 'package' : ($overview['groups'] ? 'individual' : 'base');
		return $overview;
	}

	private function rowAmount(array $row): float
	{
		return is_numeric($row['price'] ?? null) && is_numeric($row['quantity'] ?? null) ? (float)$row['price'] * (float)$row['quantity'] : 0.0;
	}

	private function money(float $amount, string $currency): string
	{
		// An own instance: the shared registry currency is reformatted by other price displays of the same request.
		$format = $this->configurationCurrency[$currency] ??= $this->_helper->Currency->getCurrency($currency !== '' ? $currency : null, 'USE_SYMBOL', Zend_Registry::get('Zend_Currency')->getLocale());
		return $format->toCurrency($amount);
	}

	// Net change of the known prices, with the options whose price is still open named.
	private function formatChange(float $amount, string $currency, array $open): string
	{
		$text = ($amount > 0 ? '+' : ($amount < 0 ? '−' : '±')).' '.$this->money(abs($amount), $currency);
		return $open ? ($this->configurationTranslator())('POSITIONS_OPTION_PRICE_PENDING', [$text, implode(', ', $open)]) : $text;
	}

	// Options of a configured main position with the reason why one cannot be added as it is: already contained in a chosen
	// package, or in conflict with chosen options; a conflicting option can deliberately replace exactly the named positions.
	protected function getPositionOptions($position, array $addedSkus = [], $currency = null)
	{
		$options = parent::getPositionOptions($position, $addedSkus, $currency);
		if ($options === null) return null;
		$sets = [];
		foreach ((new Items_Model_DbTable_Itemoptset())->getPositionSets((int)$position->itemid) as $set) $sets[(int)$set->id] = trim((string)$set->title);
		$state = $this->configurationState[(int)$position->id] ?? null;
		$translate = $this->configurationTranslator();
		$name = static fn(string $code): string => trim((string)($state['options'][$code]['title'] ?? '')) !== '' ? trim((string)$state['options'][$code]['title']).' ('.$code.')' : $code;
		foreach ($options as $option) {
			$code = trim((string)$option->sku);
			$option->group = $sets[(int)$option->optsetid] ?? '';
			$option->package = trim((string)($option->includes ?? '')) !== '';
			if ($state === null || $option->state === 'added') continue;
			if (isset($state['contents'][$code])) {
				$option->state = 'contained';
				$option->canAdd = false;
				$option->priceLabel = $translate('POSITIONS_OPTION_CONTAINED', [$name($state['contents'][$code])]);
				continue;
			}
			if (!$option->canAdd || !isset($state['options'][$code])) continue;
			$drop = Sales_Service_PositionConfiguration::replacement($state, $code);
			if ($drop === []) continue;
			$chosen = array_diff_key($state['chosen'], $state['conflicts']);
			$conflict = Items_Service_OptionRules::configuration(array_values($state['options']), $chosen + ['new' => $code])['conflicts']['new'] ?? null;
			$option->reason = $conflict ? Sales_Service_PositionConfiguration::describe($conflict + ['state' => $state], $translate) : '';
			$option->state = 'conflict';
			$option->canAdd = false;
			if ($drop === null) continue;
			$dropped = $open = [];
			$amount = 0.0;
			foreach ($drop as $positionId => $dropCode) {
				$row = $state['positions'][$positionId];
				$contents = array_map(static fn(string $content): string => trim((string)($state['options'][$content]['title'] ?? $content)), array_keys($state['contents'], $dropCode, true));
				$label = $contents ? $translate('POSITIONS_EQUIPMENT_WITH', [$name($dropCode), implode(', ', $contents)]) : $name($dropCode);
				$dropped[] = $this->rowAmount($row) > 0 ? $label.' – '.$this->money($this->rowAmount($row), (string)$row['currency']) : $label;
				$amount -= $this->rowAmount($row);
			}
			if (Items_Service_OptionRules::priceStatus($state['options'][$code]['price'] ?? null) === 'priced') $amount += (float)$state['options'][$code]['price'];
			else $open[] = $name($code);
			$option->replace = array_keys($drop);
			$option->replaceConfirm = $translate('POSITIONS_OPTION_REPLACE_CONFIRM', [$name($code), implode('; ', $dropped), $this->formatChange($amount, (string)$position->currency, $open)]);
		}
		return $options;
	}

	// A confirmed replacement removes exactly the chosen options that were shown before the new option is added, all in the
	// transaction of the add with the parent locked; when the draft changed meanwhile nothing is changed.
	protected function preparePositionAdd(array $params, ?array $before): void
	{
		$replace = $this->_getParam('replace', null);
		if ($replace === null || $before === null) return;
		$replace = array_map('intval', (array)$replace);
		$optionId = (int)$this->_getParam('optionid', 0);
		$option = $optionId > 0 ? (new Items_Model_DbTable_Itemopt())->getPosition($optionId) : null;
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		if (!$option || $params['masterid'] === null || !$permission->hasPermission($this->getPositionModule(), $params['parent'], 'delete')) throw new RuntimeException('Replacement not allowed');
		$state = Sales_Service_PositionConfiguration::forCurrentClient()->evaluate($before)[$params['masterid']] ?? null;
		$drop = $state ? Sales_Service_PositionConfiguration::replacement($state, trim((string)$option['sku'])) : null;
		$expected = array_keys($drop ?? []);
		sort($expected); sort($replace);
		if ($drop === null || $expected !== $replace) throw new DEEC_Position_ConflictException(($this->configurationTranslator())('POSITIONS_CONFIGURATION_CHANGED'));
		$this->getPositionDb()->deletePositions($expected, false);
	}

	// An option of a configured document belongs to the article of the main position it is added to.
	protected function getNewPositionData(array $params, array $parent): array
	{
		$optionId = (int)$this->_getParam('optionid', 0);
		if ($optionId > 0 && $this->isConfigured($params) && (int)$this->_getParam('itemid', 0) < 1) {
			$option = (new Items_Model_DbTable_Itemopt())->getPosition($optionId);
			$master = $params['masterid'] !== null ? $this->getPositionDb()->getById($params['masterid']) : null;
			if (!$option || !$master || (int)$master['itemid'] < 1 || (int)$option['parentid'] !== (int)$master['itemid']) throw new InvalidArgumentException('Option does not belong to the main position');
		}
		$data = parent::getNewPositionData($params, $parent);
		if (!$this->isAddedItem($params, $data)) return $data;
		// The valid special price on the document date (else today) replaces the list price when it is cheaper than the list
		// price with the customer rule; special price and customer rule never combine.
		$item = (new Items_Model_DbTable_Item())->getItemForEdit((int)$data['itemid']);
		$special = $item ? Items_Model_Entity_Item::effectiveSpecialPrice($item, (string)($parent[$params['parent'] . 'date'] ?? '') ?: date('Y-m-d')) : null;
		if ($special === null || (float)$special >= (float)$data['price']) return $data;
		$rule = $this->customerPriceRule($parent, (float)$data['price']);
		if ($rule && $this->_helper->PriceRule->usePriceRules([$rule], (float)$data['price']) <= (float)$special) return $data;
		$this->specialPriceTaken = true;
		$data['price'] = (float)$special;
		return $data;
	}

	// An item the user adds as a main position; copies, conversions, imports, shop orders and position sets are no such add.
	private function isAddedItem(array $params, array $data): bool
	{
		return $params['type'] === 'pos' && !$params['masterid'] && (int)$this->_getParam('itemid', 0) > 0 && (int)$data['itemid'] > 0 && (float)$data['price'] > 0;
	}

	// Option rules of the main positions protect configured documents also against direct requests.
	private function isConfigured(array $params): bool
	{
		return ($params['type'] ?? '') === 'pos' && in_array($params['parent'] ?? '', Sales_Service_PositionConfiguration::DOCUMENTS, true);
	}

	protected function getPositionSnapshot(array $params): ?array
	{
		return $this->isConfigured($params) ? $this->getPositionDb()->getPositions($params['parentid'])->toArray() : null;
	}

	protected function validatePositionChange(array $params, ?array $before): void
	{
		if ($before === null) return;
		$conflict = Sales_Service_PositionConfiguration::forCurrentClient()->newConflict($before, $this->getPositionDb()->getPositions($params['parentid'])->toArray());
		if ($conflict) throw new DEEC_Position_ConflictException(Sales_Service_PositionConfiguration::describe($conflict, $this->configurationTranslator()));
	}

	// Configuration texts come from the application translator, as in the finalization check.
	private function configurationTranslator(): callable
	{
		return static fn(string $key, array $args = []): string => Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate')->t($key, $args) : $key;
	}

	// An item position at 0 in an editable document asks for the price while its item or option has no sales price.
	protected function buildPositionForm($position, array $uoms, array $taxrates, array $orderingOptions, $locale, bool $readonly = false): DEEC_Form
	{
		$form = parent::buildPositionForm($position, $uoms, $taxrates, $orderingOptions, $locale, $readonly);
		// A main position at the special price of its item names the list price it replaces while the document is a draft;
		// it is derived from the current item, so finalized documents show only their stored values.
		if (!$readonly && !$position->masterid && (int)$position->itemid > 0 && (float)$position->price > 0) {
			$item = (new Items_Model_DbTable_Item())->getItemForEdit((int)$position->itemid);
			if ($item && (string)$item['sku'] === (string)$position->sku && (float)$item['specialprice'] == (float)$position->price && (float)$position->price < (float)$item['price']) {
				$this->addPriceInfo($form, $form->translate('POSITIONS_SPECIAL_PRICE', [Zend_Locale_Format::toNumber((float)$item['price'], ['precision' => 2, 'locale' => $locale])]));
			}
		}
		if ($readonly || (int)$position->itemid < 1 || (float)$position->price != 0) return $form;
		// An option the configuration notes already name with its open price or as no longer available gets no second hint.
		$state = $this->configurationState[(int)$position->masterid] ?? [];
		foreach (['open', 'unknown', 'ambiguous'] as $noted) if (isset($state[$noted][(int)$position->id])) return $form;
		$master = $position->masterid ? $this->getPositionDb()->getById((int)$position->masterid) : null;
		$price = $master ? $this->_helper->Position->salesPrice((int)$master['itemid'], (string)$position->sku) : ($position->masterid ? 0.0 : $this->_helper->Position->salesPrice((int)$position->itemid));
		if ($price === null) $this->addPriceInfo($form, $form->translate('POSITIONS_SALES_PRICE_MISSING'));
		return $form;
	}

	// Hints under the price add up, e.g. a special price in another currency than the document.
	private function addPriceInfo(DEEC_Form $form, string $text): void
	{
		$form->setElementData('price', ['info' => trim(($form->getElement('price')['info'] ?? '') . ' ' . $text)]);
	}

	// An item the user adds as a main position gets the price rule of the document's customer once, as the position rule
	// "Kundenrabatt", unless it took the special price. Copies, conversions, imports, shop orders and position sets bring
	// their own prices and rules.
	protected function afterPositionAdd(int $id, array $data, array $params, array $parent): void
	{
		if ($this->specialPriceTaken || !$this->isAddedItem($params, $data)) return;
		$rule = $this->customerPriceRule($parent, (float)$data['price']);
		if (!$rule) return;
		$rules = new Items_Model_DbTable_Pricerulepos();
		$controller = $params['parent'] . $params['type'];
		if ($rules->getByParentId($id, 'sales', $controller)) return;
		$rules->create(['module' => 'sales', 'controller' => $controller, 'parentid' => $id, 'masterid' => 0, 'possetid' => 0, 'title' => $this->view->translate('POSITIONS_CUSTOMER_DISCOUNT'), 'amount' => $rule['amount'], 'action' => $rule['action'], 'ordering' => 1]);
	}

	// The price rule of the document's customer for the list price, read where the client keeps its contacts (the parent of
	// a child client).
	private function customerPriceRule(array $parent, float $price): ?array
	{
		$client = Zend_Registry::get('Client');
		if ((int)$parent['clientid'] !== (int)$client['id']) return null;
		$contact = (new Contacts_Model_DbTable_Contact())->setClientId((int)($client['modules']['contacts'] ?? $client['id']))->getContactWithID($parent['contactid'] ?? 0);
		if (!$contact || (float)$contact['priceruleamount'] <= 0 || !array_key_exists((string)$contact['priceruleaction'], (new Application_Model_DbTable_Priceruleaction())->getPriceruleactions())) return null;
		// A discount of more than 100 percent or of at least the list price would leave no price.
		if ($contact['priceruleaction'] === 'bypercent' && (float)$contact['priceruleamount'] > 100) return null;
		if ($contact['priceruleaction'] === 'byfixed' && (float)$contact['priceruleamount'] >= $price) return null;
		return ['amount' => $contact['priceruleamount'], 'action' => $contact['priceruleaction']];
	}

	protected function afterPositionCopy(
		int $oldId,
		int $newId,
		array $params
	): void {
		$priceRules =
			$this->_helper->PriceRule
				->getPriceRulePositions(
					'sales',
					$params['parent']
						. $params['type'],
					$oldId
				);

		if (!$priceRules) {
			return;
		}

		$priceRuleDb =
			new Items_Model_DbTable_Pricerulepos();

		foreach ($priceRules as $priceRule) {
			unset($priceRule['id']);

			$priceRule['parentid'] = $newId;

			$priceRuleDb->create(
				$priceRule
			);
		}
	}
}
