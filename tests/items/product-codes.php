<?php

if(PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/items/product-codes.php (no database required).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance();
require_once $root . '/application/modules/items/services/ProductCodes.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) { fwrite(STDERR, "FAIL: $message\n"); exit(1); }
	$checks++;
}

// GTIN-8, -12, -13 and -14 with a valid check digit; everything else is doubtful, nothing is repaired.
foreach(['96385074', '036000291452', '4006381333931', '10614141000415', '00000000'] as $valid) check(Items_Service_ProductCodes::gtinValid($valid), "Valid GTIN $valid refused");
foreach(['4006381333932', '400638133393', '40063813339310', '400638133393a', ' 4006381333931', '4006-381333931', '1234567', '123456789', '', '40063813339311x'] as $invalid) {
	check(!Items_Service_ProductCodes::gtinValid($invalid), 'Invalid GTIN accepted: ' . json_encode($invalid));
}
// The public GTIN is the item's own, otherwise the manufacturer's, each only when valid.
check(Items_Service_ProductCodes::publicGtin(['gtin' => '4006381333931', 'manufacturergtin' => '96385074']) === '4006381333931', 'Own GTIN not preferred');
check(Items_Service_ProductCodes::publicGtin(['gtin' => '4006381333932', 'manufacturergtin' => ' 96385074 ']) === '96385074', 'Manufacturer GTIN not used for an invalid own one');
check(Items_Service_ProductCodes::publicGtin(['gtin' => 'n/a', 'manufacturergtin' => null]) === null && Items_Service_ProductCodes::publicGtin([]) === null, 'An invalid GTIN is published');
// Countries as ISO 3166 alpha-2 in capitals; tariff numbers with 8, 10 or 11 digits, spaces and dots allowed.
foreach(['DE', 'IT', 'CN', 'US'] as $country) check(Items_Service_ProductCodes::countryValid($country), "Country $country refused");
foreach(['de', 'DEU', 'Deutschland', 'XX', 'ZZ', 'D', ''] as $country) check(!Items_Service_ProductCodes::countryValid($country), "Country $country accepted");
foreach(['84186100', '8418 6100', '8418.61.00', '8418610090', '84186100900'] as $tariff) check(Items_Service_ProductCodes::tariffValid($tariff), "Tariff $tariff refused");
foreach(['841861', '841861001', '841861009001', '8418-6100', 'abcdefgh'] as $tariff) check(!Items_Service_ProductCodes::tariffValid($tariff), "Tariff $tariff accepted");
// Hints only for filled, doubtful values.
check(Items_Service_ProductCodes::hints(['gtin' => '', 'manufacturergtin' => null, 'origincountry' => ' ', 'ctn' => '']) === [], 'Empty values are doubtful');
check(Items_Service_ProductCodes::hints(['gtin' => '4006381333931', 'manufacturergtin' => '123', 'origincountry' => 'Deutschland', 'ctn' => '84186100'])
	=== ['manufacturergtin' => 'ITEMS_CODE_HINT_GTIN', 'origincountry' => 'ITEMS_CODE_HINT_COUNTRY'], 'Hints of doubtful codes');
check(array_keys(Items_Service_ProductCodes::hints(['gtin' => 'x', 'ctn' => '1'])) === ['gtin', 'ctn'], 'Hints for GTIN and tariff');

echo "PASS: $checks product code checks\n";
