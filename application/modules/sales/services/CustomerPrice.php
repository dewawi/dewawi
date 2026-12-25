<?php

// Start price of an item that becomes a new main position of a sales document: the special price valid on the document
// date when it is cheaper than the list price with the customer's rule, otherwise the list price with that rule. Special
// price and customer rule never combine; on a tie the customer rule applies.
class Sales_Service_CustomerPrice
{
	// ['price' => start price, 'rule' => customer rule for the position or null, 'special' => special price taken].
	public static function start(array $item, float $price, ?array $contact, string $date): array
	{
		$rule = $price > 0 ? self::rule($contact, $price) : null;
		$special = $price > 0 ? Items_Model_Entity_Item::effectiveSpecialPrice($item, $date) : null;
		$ruled = $rule ? Zend_Controller_Action_HelperBroker::getStaticHelper('PriceRule')->usePriceRules([$rule], $price) : $price;
		if ($special !== null && (float)$special < $price && (float)$special < $ruled) return ['price' => (float)$special, 'rule' => null, 'special' => true];
		return ['price' => $price, 'rule' => $rule, 'special' => false];
	}

	// The price rule of the customer contact for the list price, or null when it has none or would leave no price.
	public static function rule(?array $contact, float $price): ?array
	{
		if (!$contact || (float)$contact['priceruleamount'] <= 0 || !array_key_exists((string)$contact['priceruleaction'], (new Application_Model_DbTable_Priceruleaction())->getPriceruleactions())) return null;
		// A discount of more than 100 percent or of at least the list price would leave no price.
		if ($contact['priceruleaction'] === 'bypercent' && (float)$contact['priceruleamount'] > 100) return null;
		if ($contact['priceruleaction'] === 'byfixed' && (float)$contact['priceruleamount'] >= $price) return null;
		return ['amount' => $contact['priceruleamount'], 'action' => $contact['priceruleaction']];
	}
}
