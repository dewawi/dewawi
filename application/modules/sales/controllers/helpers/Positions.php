<?php

class Application_Controller_Action_Helper_Positions extends Zend_Controller_Action_Helper_Abstract
{
	public function getPositions($id, $document, $locale, $controller, bool $includePositionSets = true)
	{
		$currencyHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('Currency');
		$currency = $currencyHelper->getCurrency($document['currency'], 'USE_SYMBOL', $locale);
		$positionsDb = $this->getDocumentDb($controller);
		$positions = $positionsDb->getPositions($id);
		$calculation = Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->calculate($document, $positions, 'sales', $controller, null, $locale);

		if (empty($document[$controller . 'id'])) {
			$document['subtotal'] = $calculation['row']['subtotal'];
			$document['taxes'] = $calculation['row']['taxes']['total'];
			$document['total'] = $calculation['row']['total'];
		}

		$document['taxgroups'] = [];
		if (abs((float)$document['taxes'] - $calculation['row']['taxes']['total']) < 0.005) {
			foreach ($calculation['locale']['taxes'] as $rate => $value) {
				if ($rate === 'total') continue;
				$document['taxgroups'][empty($document['taxfree']) ? $rate : 0] = $value;
			}
		}
		$rates = array_unique(array_map(static function ($position) { return (float)$position['taxrate']; }, $positions->toArray()));
		$document['taxrate'] = count($rates) === 1 || !empty($document['taxfree'])
			? Zend_Locale_Format::toNumber(empty($document['taxfree']) ? reset($rates) : 0, ['precision' => 2, 'locale' => $locale])
			: null;
		$document['total_raw'] = (float)$document['total'];
		$document['taxes'] = $currency->toCurrency($document['taxes']);
		$document['subtotal'] = $currency->toCurrency($document['subtotal']);
		$document['total'] = $currency->toCurrency($document['total']);

		foreach ($positions as $position) {
			$precision = floor($position->quantity) == $position->quantity ? 0 : (round($position->quantity, 2) == $position->quantity ? 2 : 4);
			$position->manufacturerid = $calculation['row'][$position->id]['price'];
			$position->total = $calculation['locale'][$position->id]['total'];
			$position->price = $calculation['locale'][$position->id]['price'];
			$position->quantity = Zend_Locale_Format::toNumber($position->quantity, ['precision' => $precision, 'locale' => $locale]);
		}

		list($options, $optionSets) = $this->getOptions($positions, [], $currency, $controller . 'pos');
		$positionSets = $includePositionSets ? Zend_Controller_Action_HelperBroker::getStaticHelper('Position')->getDocumentPositionSets((int)$id, 'sales', $controller, $calculation, $currency) : [];
		return [$positions, $document, $options, $optionSets, $positionSets];
	}

	public function getOptions($positions, $price, $currency, $positionTable)
	{
		$options = [];
		$optionSets = [];
		$optionsDb = new Items_Model_DbTable_Itemopt();
		$optionSetsDb = new Items_Model_DbTable_Itemoptset();
		$priceRuleHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('PriceRule');

		// One array of the rows: iterating the same rowset again per main position would end this loop after the first one.
		$positions = is_array($positions) ? $positions : iterator_to_array($positions);
		foreach($positions as $position) {
			if($position->itemid && !$position->masterid) {
				$hidden = $this->replacedOptions($optionsDb->getPositions($position->itemid), $positions, (int)$position->id);
				$optionSets[$position->id] = $optionSetsDb->getPositionSets($position->itemid);
				foreach($optionSets[$position->id] as $optionSet) {
					$options[$position->id][$optionSet->id] = [];
					foreach($optionsDb->getPositions($position->itemid, $optionSet->id) as $option) {
						if(isset($hidden[(int)$option->id])) continue;
						$price = $this->calculatePrice($option, $position, $priceRuleHelper, $positionTable);
						$option->price = $this->formatPrice($option, $price, $currency);
						$options[$position->id][$optionSet->id][] = $option;
					}
				}
			}
		}

		return [$options, $optionSets];
	}

	// IDs of item options not to list for a document position: contents of a package taken over as sub-position (not
	// offered again) and standard equipment of an alternatives group in which a sub-position or package content is chosen.
	private function replacedOptions($options, $positions, int $masterId): array
	{
		$chosen = $contained = $groups = $hidden = [];
		foreach($positions as $position) if((int)$position->masterid === $masterId && trim((string)$position->sku) !== '') $chosen[trim((string)$position->sku)] = true;
		if(!$chosen) return [];
		foreach($options as $option) if(isset($chosen[trim((string)$option->sku)])) {
			foreach(preg_split('/\s*[;\r\n]+\s*/u', trim((string)($option->includes ?? ''))) as $code) if($code !== '') $contained[$code] = true;
		}
		foreach($options as $option) {
			$code = trim((string)$option->sku);
			if((isset($chosen[$code]) || isset($contained[$code])) && trim((string)($option->configgroup ?? '')) !== '') $groups[trim((string)$option->configgroup)] = true;
		}
		foreach($options as $option) {
			$code = trim((string)$option->sku);
			if(isset($chosen[$code])) continue;
			$standard = $option->price === null || (is_numeric($option->price) && (float)$option->price === 0.0);
			if($standard ? isset($groups[trim((string)($option->configgroup ?? ''))]) : isset($contained[$code])) $hidden[(int)$option->id] = true;
		}
		return $hidden;
	}

	private function calculatePrice($option, $position, $priceRuleHelper, $positionTable)
	{
		if($position->pricerulemaster) {
			$priceRules = $priceRuleHelper->getPriceRulePositions('sales', $positionTable, $position->id);
			if(!in_array($option->price, [0, -1, -2])) {
				return $priceRuleHelper->usePriceRules($priceRules, $option->price);
			}
		}
		return $option->price;
	}

	private function formatPrice($option, $price, $currency)
	{
		if(in_array($option->price, [0, -1, -2])) {
			return $price;
		}
		return $currency->toCurrency($price);
	}

	protected function getDocumentDb(string $controller)
	{
		$class = 'Sales_Model_DbTable_' . ucfirst($controller) . 'pos';
		return new $class();
	}
}
