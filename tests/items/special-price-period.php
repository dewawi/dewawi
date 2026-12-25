<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// The special price of an item on a day: Items_Model_Entity_Item::activeSpecialPrice(). Run with:
// php tests/items/special-price-period.php (no database required).
$root = dirname(__DIR__, 2);
require_once $root . '/application/modules/items/models/Entity/Item.php';

$checks = 0;
function checkPeriod(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}

$item = ['price' => '100.0000', 'specialprice' => '79.9000', 'specialpricefrom' => '2027-03-01', 'specialpriceuntil' => '2027-03-31'];
$active = static fn(array $changes, string $date) => Items_Model_Entity_Item::activeSpecialPrice(array_replace($item, $changes), $date);
// Both days of the period count; the day before and after do not. The stored value comes back unchanged.
foreach (['2027-02-28' => null, '2027-03-01' => '79.9000', '2027-03-15' => '79.9000', '2027-03-31' => '79.9000', '2027-04-01' => null] as $date => $expected) {
	checkPeriod($active([], $date) === $expected, "Special price on $date");
}
// An empty side is open; without a period, and for rows read without the period columns, the special price applies as before.
checkPeriod($active(['specialpricefrom' => null], '2000-01-01') === '79.9000' && $active(['specialpriceuntil' => ''], '2099-12-31') === '79.9000', 'Open sides');
checkPeriod($active(['specialpricefrom' => null, 'specialpriceuntil' => null], '2027-06-01') === '79.9000', 'Without a period');
checkPeriod(Items_Model_Entity_Item::activeSpecialPrice(['specialprice' => '5'], '2027-06-01') === '5', 'Without the period columns');
// An empty or zero value is no special price; an invalid one comes back whatever its period, so that callers refuse it.
foreach ([null, '', '0', '0.0000'] as $value) checkPeriod($active(['specialprice' => $value], '2027-03-15') === null, 'No special price: ' . var_export($value, true));
foreach (['-1', 'abc'] as $value) checkPeriod($active(['specialprice' => $value], '2027-04-01') === $value, 'Invalid special price hidden by its period: ' . $value);
// A period that ends before it begins never applies.
checkPeriod($active(['specialpricefrom' => '2027-04-01', 'specialpriceuntil' => '2027-03-31'], '2027-03-31') === null, 'Inverted period');
// Without a date the day of the application's time zone counts.
$today = date('Y-m-d');
checkPeriod(Items_Model_Entity_Item::activeSpecialPrice(['specialprice' => '1', 'specialpricefrom' => $today, 'specialpriceuntil' => $today]) === '1', 'Today by default');
// The price of a sale: only a number above 0 inside its period, otherwise none and the list price applies.
$effective = static fn(array $changes, string $date) => Items_Model_Entity_Item::effectiveSpecialPrice(array_replace($item, $changes), $date);
checkPeriod($effective([], '2027-03-01') === '79.9000' && $effective([], '2027-03-31') === '79.9000', 'Effective inside the period');
checkPeriod($effective([], '2027-02-28') === null && $effective([], '2027-04-01') === null, 'Not effective outside the period');
foreach ([null, '', '0', '-1', 'abc'] as $value) checkPeriod($effective(['specialprice' => $value], '2027-03-15') === null, 'Not effective: ' . var_export($value, true));
checkPeriod($effective(['specialpricefrom' => null, 'specialpriceuntil' => null], '2099-01-01') === '79.9000', 'Effective without a period');
echo "PASS: {$checks} special price period checks\n";
