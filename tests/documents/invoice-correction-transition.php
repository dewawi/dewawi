<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Transitions of § 27 Abs. 38 Nr. 1 and 2 UStG for invoice corrections: Sales_Service_InvoiceCorrectionService with a fixed day
// of issue and transmission. Run with: php tests/documents/invoice-correction-transition.php (no database required).
$root = dirname(__DIR__, 2);
require_once $root . '/application/modules/sales/services/InvoiceCorrectionService.php';

$checks = 0;
function checkTransition(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}
function refusedWith(callable $call): string
{
	try { $call(); } catch (RuntimeException $error) { return $error->getMessage(); }
	return '';
}

$service = static fn(string $today) => new Sales_Service_InvoiceCorrectionService($today);
$delivered = static fn(string $day) => ['deliverydate' => $day, 'invoicedate' => '2027-02-01'];
$turnover = ['turnover_confirmed' => '1', 'turnover_year' => '2026'];

// Nr. 1: a supply of 2025 or 2026, issued until 30 June 2027 (BMF 03.12.2026); from 1 July 2027 no transition for these supplies.
foreach ([['2025-01-01', '2025-01-01', ''], ['2026-12-31', '2026-12-31', ''], ['2026-12-31', '2027-01-01', ''], ['2025-01-01', '2027-06-30', ''], ['2026-12-31', '2027-07-01', 'CORRECTION_TRANSITION_NOT_APPLICABLE'],
	['2024-12-31', '2026-06-01', 'CORRECTION_TRANSITION_NOT_APPLICABLE'], ['2027-01-01', '2027-01-02', 'CORRECTION_TRANSITION_NOT_APPLICABLE']] as [$supply, $today, $expected]) {
	checkTransition(refusedWith(fn() => $service($today)->transition('transition_2026', $delivered($supply), [])) === $expected, "Nr. 1 supply $supply issued $today");
}
// No other basis takes a 2026 supply past its deadline: neither the turnover confirmation nor the 2027 scope.
checkTransition(refusedWith(fn() => $service('2027-07-01')->transition('transition_2026', $delivered('2026-12-31'), $turnover)) === 'CORRECTION_TRANSITION_NOT_APPLICABLE', 'Turnover confirmation extended Nr. 1');
checkTransition(refusedWith(fn() => $service('2027-07-01')->transition('transition_2027_turnover', $delivered('2026-12-31'), $turnover)) === 'CORRECTION_TRANSITION_NOT_APPLICABLE', 'A 2026 supply under the 2027 scope');
$record = $service('2027-06-30')->transition('transition_2026', $delivered('2026-12-31'), $turnover);
checkTransition($record === ['supply_date' => '2026-12-31', 'supply_date_basis' => 'deliverydate', 'deadline' => '2027-06-30'], 'Nr. 1 record ' . json_encode($record));

// Nr. 2: a supply of 2027, issued until 31 December 2027, only with the confirmed turnover of the calendar year before the supply.
foreach ([['2027-01-01', '2027-01-01', $turnover, ''], ['2027-12-31', '2027-12-31', $turnover, ''], ['2027-12-31', '2028-01-01', $turnover, 'CORRECTION_TRANSITION_NOT_APPLICABLE'],
	['2026-12-31', '2027-01-04', $turnover, 'CORRECTION_TRANSITION_NOT_APPLICABLE'], ['2028-01-01', '2027-12-31', $turnover, 'CORRECTION_TRANSITION_NOT_APPLICABLE'],
	['2027-03-01', '2027-03-02', [], 'CORRECTION_TURNOVER_REQUIRED'], ['2027-03-01', '2027-03-02', ['turnover_confirmed' => '0', 'turnover_year' => '2026'], 'CORRECTION_TURNOVER_REQUIRED'],
	['2027-03-01', '2027-03-02', ['turnover_confirmed' => '1', 'turnover_year' => '2027'], 'CORRECTION_TURNOVER_REQUIRED'], ['2027-03-01', '2027-03-02', ['turnover_confirmed' => '1'], 'CORRECTION_TURNOVER_REQUIRED'], ['2027-03-01', '2027-03-02', ['turnover_confirmed' => '1', 'turnover_year' => ['2026']], 'CORRECTION_TURNOVER_REQUIRED'], ['2027-03-01', '2027-03-02', ['turnover_confirmed' => '1', 'turnover_year' => 2026], 'CORRECTION_TURNOVER_REQUIRED']] as [$supply, $today, $approval, $expected]) {
	checkTransition(refusedWith(fn() => $service($today)->transition('transition_2027_turnover', $delivered($supply), $approval)) === $expected, "Nr. 2 supply $supply issued $today " . json_encode($approval));
}
$record = $service('2027-12-31')->transition('transition_2027_turnover', $delivered('2027-06-30'), $turnover);
checkTransition($record === ['supply_date' => '2027-06-30', 'supply_date_basis' => 'deliverydate', 'deadline' => '2027-12-31', 'turnover_year' => 2026, 'turnover_limit' => 800000], 'Nr. 2 record ' . json_encode($record));

// Without a delivery date the invoice date counts only once an administrator confirms it; no silent fallback.
$undated = ['deliverydate' => null, 'invoicedate' => '2026-11-30'];
checkTransition(refusedWith(fn() => $service('2026-12-01')->transition('transition_2026', $undated, [])) === 'CORRECTION_SUPPLY_DATE_REQUIRED', 'Invoice date used without confirmation');
checkTransition(refusedWith(fn() => $service('2026-12-01')->transition('transition_2026', ['deliverydate' => '0000-00-00'] + $undated, [])) === 'CORRECTION_SUPPLY_DATE_REQUIRED', 'Zero delivery date counted as a supply day');
checkTransition($service('2026-12-01')->transition('transition_2026', $undated, ['supply_date_confirmed' => '1'])['supply_date_basis'] === 'invoicedate_confirmed', 'Confirmed invoice date not taken');
checkTransition(refusedWith(fn() => $service('2027-07-01')->transition('transition_2026', $undated, ['supply_date_confirmed' => '1'])) === 'CORRECTION_TRANSITION_NOT_APPLICABLE', 'Confirmed 2026 supply after the deadline');
checkTransition(Sales_Service_InvoiceCorrectionService::supplyDate(['deliverydate' => '2026-05-04', 'invoicedate' => '2026-06-01'], ['supply_date_confirmed' => '1']) === ['2026-05-04', 'deliverydate'], 'Confirmation replaced a stated delivery date');

// Offered scopes follow the supply day and the deadline; EDI is never offered.
checkTransition($service('2026-12-31')->transitionScopes($delivered('2026-12-31')) === ['transition_2026'], 'Scopes on 31.12.2026');
checkTransition($service('2027-06-30')->transitionScopes($delivered('2026-12-31')) === ['transition_2026'], 'A 2026 supply not offered on 30.06.2027');
checkTransition($service('2027-07-01')->transitionScopes($delivered('2026-12-31')) === [], 'A 2026 transition offered after 30.06.2027');
checkTransition($service('2027-01-01')->transitionScopes($delivered('2027-01-01')) === ['transition_2027_turnover'], 'Scopes on 01.01.2027');
checkTransition($service('2028-01-01')->transitionScopes($delivered('2027-12-31')) === [], 'A 2027 transition offered in 2028');
checkTransition($service('2026-06-01')->transitionScopes(['deliverydate' => null, 'invoicedate' => null]) === [], 'Scopes without any date');
checkTransition(!array_filter(array_keys(Sales_Service_InvoiceCorrectionService::TRANSITIONS), static fn(string $scope) => stripos($scope, 'edi') !== false), 'An EDI scope exists');
foreach (['2026-02-30', '26-12-31', ''] as $day) { try { new Sales_Service_InvoiceCorrectionService($day); $invalid = false; } catch (InvalidArgumentException $error) { $invalid = true; } checkTransition($invalid, 'Invalid day accepted: ' . $day); }

// Transmission follows the deadline the code sets for the stored basis and the supply day of the stored snapshot, never the stored deadline.
// A record without a stored supply day (approved before it was recorded) keeps the transition period itself unless its snapshot shows a supply in it.
$record = static fn(string $scope, array $document, ?array $transition = null) => ['format_scope' => $scope, 'snapshot' => ['source' => ['document' => $document]], 'approval_json' => json_encode(['original_confirmed_for_correction' => true] + ($transition ? ['transition' => $transition] : []))];
$undated = ['deliverydate' => null, 'invoicedate' => '2026-11-30'];
foreach ([[$record('transition_2026', $delivered('2026-11-30')), '2026-12-31', true], [$record('transition_2026', $delivered('2026-11-30')), '2027-06-30', true], [$record('transition_2026', $delivered('2026-11-30')), '2027-07-01', false],
	[$record('transition_2026', $delivered('2025-01-01'), ['supply_date' => '2025-01-01', 'supply_date_basis' => 'deliverydate', 'deadline' => '2099-12-31']), '2027-07-01', false],
	[$record('transition_2026', $undated, ['supply_date' => '2026-11-30', 'supply_date_basis' => 'invoicedate_confirmed', 'deadline' => '2027-06-30']), '2027-06-30', true],
	[$record('transition_2026', $undated), '2026-12-31', true], [$record('transition_2026', $undated), '2027-01-01', false], [$record('transition_2026', $undated, ['supply_date_basis' => 'deliverydate']), '2027-01-01', false],
	[$record('transition_2026', $delivered('2027-02-01')), '2026-12-31', true], [$record('transition_2026', $delivered('2027-02-01')), '2027-03-01', false], [$record('transition_2026', $delivered('2024-12-31')), '2027-03-01', false],
	[$record('transition_2027_turnover', $delivered('2027-03-01'), ['supply_date_basis' => 'deliverydate']), '2027-12-31', true], [$record('transition_2027_turnover', $delivered('2027-03-01')), '2028-01-01', false],
	[$record('transition_2027_turnover', $delivered('2026-11-30')), '2027-03-01', false],
	[$record('transition_2025_removed', $delivered('2026-11-30')), '2026-01-01', false], [$record('edi', $delivered('2026-11-30')), '2026-01-01', false], [$record('structured_required', $delivered('2026-11-30')), '2026-01-01', false], [$record('', $delivered('2026-11-30')), '2026-01-01', false],
	[$record('consumer', $undated), '2030-01-01', true], [$record('pre2025_supply', $undated), '2030-01-01', true], [$record('outside_domestic_scope', $undated), '2030-01-01', true]] as $n => [$row, $today, $expected]) {
	checkTransition($service($today)->transmittable($row) === $expected, "Transmission case $n ({$row['format_scope']}) on $today");
}

echo 'PASS: ' . $checks . " invoice correction transition checks; supply day, deadlines of issue and transmission, turnover confirmation, no EDI scope\n";
