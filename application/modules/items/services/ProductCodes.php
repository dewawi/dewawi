<?php

// Checks of product codes that only inform: GTIN with its check digit, country of origin as ISO 3166 alpha-2 code and
// customs tariff number. Stored values are never changed or refused because of them; the item page and the import
// preview name a doubtful value, and public outputs (feed, structured data) take only a valid GTIN.
class Items_Service_ProductCodes
{
	public const HINTS = ['gtin' => 'ITEMS_CODE_HINT_GTIN', 'manufacturergtin' => 'ITEMS_CODE_HINT_GTIN', 'origincountry' => 'ITEMS_CODE_HINT_COUNTRY', 'ctn' => 'ITEMS_CODE_HINT_TARIFF'];

	// GTIN-8, -12 (UPC-A), -13 (EAN) or -14 of digits only, with a valid check digit.
	public static function gtinValid(string $value): bool
	{
		if(!preg_match('/^(?:\d{8}|\d{12,14})$/D', $value)) return false;
		$digits = array_reverse(str_split($value));
		$sum = 0;
		foreach(array_slice($digits, 1) as $index => $digit) $sum += (int)$digit * ($index % 2 === 0 ? 3 : 1);
		return (10 - $sum % 10) % 10 === (int)$digits[0];
	}

	// The GTIN to publish: the item's own GTIN, otherwise the manufacturer's, each only when valid; null when neither is.
	public static function publicGtin(array $item): ?string
	{
		foreach(['gtin', 'manufacturergtin'] as $field) {
			$value = trim((string)($item[$field] ?? ''));
			if(self::gtinValid($value)) return $value;
		}
		return null;
	}

	public static function countryValid(string $value): bool
	{
		static $codes = null;
		$codes ??= array_diff_key(Zend_Locale::getTranslationList('Territory', 'en', 2), ['ZZ' => true]);
		return preg_match('/^[A-Z]{2}$/D', $value) === 1 && isset($codes[$value]);
	}

	// Combined Nomenclature (8 digits), TARIC (10) or the 11-digit German code number; spaces and dots group the digits.
	public static function tariffValid(string $value): bool
	{
		return preg_match('/^(?:\d{8}|\d{10,11})$/D', str_replace([' ', '.'], '', $value)) === 1;
	}

	// field => hint text key for every filled code that does not pass its check; empty values are not doubtful.
	public static function hints(array $item): array
	{
		$hints = [];
		foreach(self::HINTS as $field => $hint) {
			$value = trim((string)($item[$field] ?? ''));
			if($value === '') continue;
			$valid = $field === 'origincountry' ? self::countryValid($value) : ($field === 'ctn' ? self::tariffValid($value) : self::gtinValid($value));
			if(!$valid) $hints[$field] = $hint;
		}
		return $hints;
	}
}
