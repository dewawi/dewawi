<?php

if(PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/items/trade-blocked.php (no database).
// The purchase and sales approval rule: only 0 blocks, each direction for itself; NULL, 1, '' and a missing column allow.
error_reporting(E_ALL);
require_once dirname(__DIR__, 2) . '/application/modules/items/models/Entity/Item.php';

$checks = 0;
function checkTrade(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if(!$condition) throw new RuntimeException($message);
}

foreach([[0, true], ['0', true], [null, false], [1, false], ['1', false], ['', false]] as [$value, $blocked]) {
	foreach(['purchase' => 'purchaseenabled', 'sales' => 'salesenabled'] as $direction => $field) {
		checkTrade(Items_Model_Entity_Item::tradeBlocked([$field => $value], $direction) === $blocked, $direction . ' with ' . var_export($value, true));
	}
}
checkTrade(!Items_Model_Entity_Item::tradeBlocked([], 'purchase') && !Items_Model_Entity_Item::tradeBlocked(['id' => 5], 'sales'), 'A missing column blocks');
checkTrade(Items_Model_Entity_Item::tradeBlocked(['purchaseenabled' => 0, 'salesenabled' => null], 'purchase') && !Items_Model_Entity_Item::tradeBlocked(['purchaseenabled' => 0, 'salesenabled' => null], 'sales'), 'A purchase block blocks sales');
checkTrade(!Items_Model_Entity_Item::tradeBlocked(['purchaseenabled' => 1, 'salesenabled' => '0'], 'purchase') && Items_Model_Entity_Item::tradeBlocked(['purchaseenabled' => 1, 'salesenabled' => '0'], 'sales'), 'A sales block blocks purchase');
foreach(['sale', 'Purchase', '', 'purchaseenabled'] as $direction) {
	try {
		Items_Model_Entity_Item::tradeBlocked(['purchaseenabled' => 0, 'salesenabled' => 0], $direction);
		checkTrade(false, 'Unknown direction accepted: ' . $direction);
	} catch(InvalidArgumentException $e) {
		checkTrade(true, '');
	}
}
echo 'PASS trade blocked (' . $checks . " checks)\n";
