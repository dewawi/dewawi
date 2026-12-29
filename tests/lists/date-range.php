<?php

if(PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/lists/date-range.php (no database required). The named periods of the list filters and the start
// page chart on fixed days, above all month ends and the turn of the year, where strtotime('-1 month') overflows.
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Europe/Berlin');
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Controller/Action/Helper/Abstract.php';
require_once $root . '/application/controllers/helpers/Params.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}

$helper = new Application_Controller_Action_Helper_Params();
$cases = [
	'2026-12-31' => ['lastMonth' => ['2026-11-01', '2026-11-30'], 'last12Months' => ['2026-01-01', '2026-12-31'], 'thisMonth' => ['2026-12-01', '2026-12-31'],
		'thisYear' => ['2026-01-01', '2026-12-31'], 'lastYear' => ['2025-01-01', '2025-12-31'], 'yesterday' => ['2026-12-30', '2026-12-30']],
	'2027-01-01' => ['lastMonth' => ['2026-12-01', '2026-12-31'], 'last12Months' => ['2026-02-01', '2027-01-01'], 'thisYear' => ['2027-01-01', '2027-12-31'],
		'lastYear' => ['2026-01-01', '2026-12-31'], 'yesterday' => ['2026-12-31', '2026-12-31'], 'last7days' => ['2026-12-25', '2027-01-01']],
	'2027-01-31' => ['lastMonth' => ['2026-12-01', '2026-12-31'], 'last12Months' => ['2026-02-01', '2027-01-31']],
	'2027-03-31' => ['lastMonth' => ['2027-02-01', '2027-02-28'], 'last12Months' => ['2026-04-01', '2027-03-31'], 'thisMonth' => ['2027-03-01', '2027-03-31']],
	'2027-03-29' => ['lastMonth' => ['2027-02-01', '2027-02-28']],
	'2028-02-29' => ['lastMonth' => ['2028-01-01', '2028-01-31'], 'thisMonth' => ['2028-02-01', '2028-02-29'], 'lastYear' => ['2027-01-01', '2027-12-31'],
		'last12Months' => ['2027-03-01', '2028-02-29']],
	'2028-03-31' => ['lastMonth' => ['2028-02-01', '2028-02-29']],
	'2026-12-29' => ['lastMonth' => ['2026-11-01', '2026-11-30'], 'today' => ['2026-12-29', '2026-12-29'], 'last30days' => ['2026-11-29', '2026-12-29']],
];
foreach($cases as $day => $ranges) {
	// Early, noon and late on the day, so that the time of the request never moves a period.
	foreach(['00:00:01', '12:00:00', '23:59:59'] as $time) {
		$now = strtotime($day . ' ' . $time);
		foreach($ranges as $range => [$from, $to]) {
			$actual = $helper->getDateRange($range, $now);
			check($actual === ['from' => $from, 'to' => $to], "$range on $day $time: " . json_encode($actual));
		}
	}
}

// Without a reference time the helper counts from today, as the list filters call it.
check($helper->getDateRange('today') === ['from' => date('Y-m-d'), 'to' => date('Y-m-d')], 'Today without reference time changed');
check($helper->getDateRange('unknown', strtotime('2026-12-29 12:00:00')) === ['from' => '2026-11-29', 'to' => '2026-12-29'], 'The default period changed');

echo "PASS date-range ({$checks} checks)\n";
