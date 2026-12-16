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

	// Open points of each configured main position in an editable document: conflicts, unmet requirements, open prices and
	// options that are no longer available, each with the next step. Contents of chosen packages are not offered again.
	private function getConfigurationNotes(array $params, array $parent, $positions): array
	{
		if (!$this->isConfigured($params) || $this->isPositionParentReadonly($parent)) return [];
		$this->configurationState = Sales_Service_PositionConfiguration::forCurrentClient()->evaluate($positions);
		$translate = $this->configurationTranslator();
		$notes = [];
		foreach ($this->configurationState as $masterId => $state) {
			$name = static fn(string $code): string => trim((string)($state['options'][$code]['title'] ?? '')) !== '' ? trim((string)$state['options'][$code]['title']).' ('.$code.')' : $code;
			foreach ($state['conflicts'] as $conflict) $notes[$masterId][] = Sales_Service_PositionConfiguration::describe($conflict + ['state' => $state], $translate);
			foreach ($state['missing'] as $missing) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_REQUIRES', [$name($missing['code']), implode($translate('POSITIONS_CONFIGURATION_OR'), array_map($name, $missing['requires']))]);
			foreach ($state['unknown'] as $code) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_UNKNOWN', [$code]);
			foreach ($state['ambiguous'] as $code) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_AMBIGUOUS', [$code]);
			foreach ($state['open'] as $code) $notes[$masterId][] = $translate('POSITIONS_CONFIGURATION_PRICE_OPEN', [$name($code)]);
		}
		// Equipment choices of the inquiry a quote was prepared from that are still open.
		$equipment = $params['parent'] === 'quote' ? (new DEEC_Document_FinalizeValidator())->inquiryEquipment((int)$params['parentid']) : null;
		foreach ($equipment !== null ? $positions : [] as $position) {
			if ($position->masterid || (int)$position->itemid !== (int)($equipment['machine']['itemid'] ?? 0)) continue;
			$open = Sales_Service_PositionConfiguration::openInquiryChoices($this->configurationState[(int)$position->id] ?? null, $equipment);
			foreach ($open['required'] as $groups) $notes[(int)$position->id][] = $translate('POSITIONS_CONFIGURATION_CHOICE_REQUIRED', [implode(', ', $groups)]);
			foreach ($open['supplier'] as $group) $notes[(int)$position->id][] = $translate('POSITIONS_CONFIGURATION_CHOICE_SUPPLIER', [$group]);
			break;
		}
		return $notes;
	}

	protected function getPositionOptions($position, array $addedSkus = [], $currency = null)
	{
		$options = parent::getPositionOptions($position, $addedSkus, $currency);
		$contents = $this->configurationState[(int)$position->id]['contents'] ?? [];
		foreach ($options ?? [] as $option) if ($option->state !== 'added' && isset($contents[trim((string)$option->sku)])) {
			$option->state = 'contained';
			$option->canAdd = false;
			$option->priceLabel = ($this->configurationTranslator())('POSITIONS_OPTION_CONTAINED', [$contents[trim((string)$option->sku)]]);
		}
		return $options;
	}

	// Option rules of the main positions protect configured documents also against direct requests.
	private function isConfigured(array $params): bool
	{
		return $params['type'] === 'pos' && in_array($params['parent'], Sales_Service_PositionConfiguration::DOCUMENTS, true);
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
