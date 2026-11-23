<?php

class Application_Controller_Action_Helper_Calculate extends Zend_Controller_Action_Helper_Abstract
{
	public function direct(int $id, string $module, string $controller, ?int $clientId = null)
	{
		$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller);
		$classPos = $class . 'pos';

		if (!class_exists($class) || !class_exists($classPos)) {
			throw new RuntimeException(
				'Calculation classes not found: ' . $class . ', ' . $classPos
			);
		}

		if ($clientId !== null) {
			$owner = $clientId;
		} else {
			$client = Zend_Registry::get('Client');
			$owner = (int)($client['modules'][$module] ?? $client['id']);
		}
		if ($owner <= 0) throw new RuntimeException('Client context is missing');
		$objectDb = (new $class())->setClientId($owner);
		$object = $objectDb->getById($id);

		if ($object === null) {
			throw new RuntimeException(
				'Calculation parent not found: ' . $id
			);
		}

		$positionsDb = (new $classPos())->setClientId($owner);
		$positions = $positionsDb->getPositions($id);
		$calculations = $this->calculate($object, $positions, $module, $controller, $owner);

		foreach ($positions as $position) {
			$positionsDb->updatePosition($position->id, ['total' => $calculations['row'][$position->id]['gross']]);
		}

		$objectDb->updateById($id, [
			'subtotal' => $calculations['row']['subtotal'],
			'taxes'    => $calculations['row']['taxes']['total'],
			'total'    => $calculations['row']['total'],
		]);

		return $calculations;
	}

	public function calculate(array $object, $positions, string $module, string $controller, ?int $clientId = null, $locale = null, bool $applyPriceRules = true): array
	{
		$calculations = ['row' => ['subtotal' => 0, 'taxes' => []], 'locale' => []];
		$currencyHelper = Zend_Controller_Action_HelperBroker::getStaticHelper('Currency');
		$currency = $currencyHelper->getCurrency($object['currency'], 'USE_SYMBOL', $locale);
		$prices = $applyPriceRules ? Zend_Controller_Action_HelperBroker::getStaticHelper('PriceRule')->usePriceRulesOnPositions($positions, $module, $controller . 'pos', $clientId) : ['calculated' => []];

		foreach ($positions as $position) {
			$price = $applyPriceRules ? $prices['calculated'][$position->id] : (float)$position->price;
			$net = round($price * $position->quantity, 2);
			$rate = empty($object['taxfree']) ? (float)$position->taxrate : 0;
			$tax = $net * $rate / 100;
			// String keys preserve fractional tax rates instead of truncating them to integers.
			$rateKey = (string)(float)$position->taxrate;
			$calculations['row'][$position->id] = ['price' => $price, 'total' => $net, 'gross' => round($net + $tax, 2)];
			$calculations['row']['subtotal'] += $net;
			$calculations['row']['taxes'][$rateKey] = ($calculations['row']['taxes'][$rateKey] ?? 0) + $tax;
			$calculations['locale'][$position->id] = [
				'price' => $currency->toCurrency($price, ['precision' => round($price, 2) == $price ? 2 : 4]),
				'total' => $currency->toCurrency($net),
			];
		}

		$setByPosition = [];
		foreach ($positions as $position) $setByPosition[(int)$position->id] = (int)($position->possetid ?? 0);
		$calculations['sets'] = ['row' => [], 'locale' => []];
		foreach ($positions as $position) {
			$setId = $setByPosition[(int)($position->masterid ?? 0)] ?? $setByPosition[(int)$position->id];
			$calculations['sets']['row'][$setId] = ($calculations['sets']['row'][$setId] ?? 0) + $calculations['row'][$position->id]['total'];
		}
		foreach ($calculations['sets']['row'] as $setId => &$net) {
			$net = round($net, 2);
			$calculations['sets']['locale'][$setId] = $currency->toCurrency($net);
		}
		unset($net);

		// Round each tax group before adding it to the document total.
		$calculations['row']['taxes'] = array_map(static function ($tax) { return round($tax, 2); }, $calculations['row']['taxes']);
		$calculations['row']['taxes']['total'] = round(array_sum($calculations['row']['taxes']), 2);
		$calculations['row']['subtotal'] = round($calculations['row']['subtotal'], 2);
		$calculations['row']['total'] = round($calculations['row']['subtotal'] + $calculations['row']['taxes']['total'], 2);
		$calculations['locale']['subtotal'] = $currency->toCurrency($calculations['row']['subtotal']);
		$calculations['locale']['total'] = $currency->toCurrency($calculations['row']['total']);
		foreach ($calculations['row']['taxes'] as $key => $value) {
			$calculations['locale']['taxes'][$key] = $currency->toCurrency($value);
		}
		return $calculations;
	}
}
