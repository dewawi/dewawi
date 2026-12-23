<?php

class Zend_View_Helper_StockQuantity extends Zend_View_Helper_Abstract
{
	// A stock quantity in the user's number format, with only the decimals it needs (12.5000 -> 12,5).
	public function StockQuantity($value): string
	{
		$number = (float)$value;
		$plain = rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.');
		$decimals = ($point = strpos($plain, '.')) === false ? 0 : strlen($plain) - $point - 1;
		return Zend_Locale_Format::toNumber($number, ['locale' => Zend_Registry::get('Zend_Locale'), 'precision' => $decimals]);
	}
}
