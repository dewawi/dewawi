<?php

class Purchases_PositionController extends DEEC_Controller_PositionAction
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
						'purchases',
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

	private array $parents = [];
	private ?array $uoms = null;

	// Purchase documents are priced at the purchase price: a sales price is never taken over, an unknown one is entered. A
	// new position of an item takes the valid price of the document's supplier instead of the item's general purchase price
	// (Purchases_Service_SupplierPrice) and names the supplier's order number in its description. Copies, conversions and
	// imports never change prices.
	protected function getNewPositionData(array $params, array $parent): array
	{
		$data = parent::getNewPositionData($params, $parent);
		$data['price'] = $data['cost'] ?? 0;
		$itemId = (int)$this->_getParam('itemid', 0);
		$item = $itemId > 0 && (int)$data['itemid'] === $itemId ? (new Items_Model_DbTable_Item())->getItemForEdit($itemId) : null;
		if (!$item) return $data;
		$supplier = Purchases_Service_SupplierPrice::resolve($item, $parent, $params['parent'], (string)$data['uom'], $this->itemUom($item));
		if ($supplier['row']) $data['cost'] = $data['price'] = (float)$supplier['row']['cost'];
		if ($supplier['sku'] !== null) {
			$translate = new DEEC_Translate((string)($parent['language'] ?? ''));
			$translate->loadModule('purchases');
			$data['description'] = $translate->t('POSITIONS_SUPPLIER_SKU', [$supplier['sku']]) . ((string)$data['description'] !== '' ? "\n" . $data['description'] : '');
		}
		return $data;
	}

	// A position of an item without a purchase price asks for the price under its price field until one is entered. With the
	// right to view purchase prices, a draft position of an item names whether its price is the supplier's or why the
	// general purchase price applies, while the price is still the one taken over.
	protected function buildPositionForm($position, array $uoms, array $taxrates, array $orderingOptions, $locale, bool $readonly = false): DEEC_Form
	{
		$form = parent::buildPositionForm($position, $uoms, $taxrates, $orderingOptions, $locale, $readonly);
		$infos = [];
		if ((int)$position->itemid > 0 && (float)$position->cost <= 0 && (float)$position->price == 0) $infos[] = $form->translate('POSITIONS_PURCHASE_PRICE_MISSING');
		$item = !$readonly && (int)$position->itemid > 0 && DEEC_Permission::purchasePrices('view') ? (new Items_Model_DbTable_Item())->getItemForEdit((int)$position->itemid) : null;
		$parent = $item && (string)$item['sku'] === (string)$position->sku ? $this->positionParent((int)$position->parentid) : null;
		if ($parent) {
			$supplier = Purchases_Service_SupplierPrice::resolve($item, $parent, (string)$this->_getParam('parent'), (string)$position->uom, $this->itemUom($item));
			if ($supplier['row'] && (float)$position->price == (float)$supplier['row']['cost']) {
				$until = $supplier['row']['validuntil'];
				$infos[] = $until === null ? $form->translate('POSITIONS_SUPPLIER_PRICE_OPEN') : $form->translate('POSITIONS_SUPPLIER_PRICE', [date('d.m.Y', strtotime($until))]);
			} elseif ($supplier['reason'] !== null && (float)$position->price == (float)$item['cost']) {
				$infos[] = $form->translate('POSITIONS_SUPPLIER_PRICE_' . strtoupper($supplier['reason']));
			}
		}
		if ($infos) $form->setElementData('price', ['info' => implode(' ', $infos)]);
		return $form;
	}

	// The title of the item's unit, null when the item has none and '' when its unit is no longer known.
	private function itemUom(array $item): ?string
	{
		$uomId = (int)($item['uomid'] ?? 0);
		$this->uoms ??= $this->getPositionUoms();
		return $uomId > 0 ? (string)($this->uoms[$uomId] ?? '') : null;
	}

	private function positionParent(int $id): ?array
	{
		if (!array_key_exists($id, $this->parents)) $this->parents[$id] = $this->getParentDb()->getById($id) ?: null;
		return $this->parents[$id];
	}

	protected function afterPositionCopy(
		int $oldId,
		int $newId,
		array $params
	): void {
		$priceRules =
			$this->_helper->PriceRule
				->getPriceRulePositions(
					'purchases',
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
