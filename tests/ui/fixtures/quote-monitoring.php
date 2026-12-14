<?php

// UI6: synthetic quote monitoring matrix for the read-only page fixture (fixture_monitoring=1, with fixture_data=dense).
// Every quote row gets one monitoring scenario; dates are relative to today so the due states stay stable.
// The adapter returns whole tables, so rows are given in the order and aggregation of the real queries.
if (PHP_SAPI !== 'cli' && !isset($adapter)) { http_response_code(404); exit; }

$day = static fn(int $offset): string => date('Y-m-d', strtotime(($offset >= 0 ? '+' : '') . $offset . ' days'));
$long = "Wir haben intern noch Fragen zur Aufstellung des Verflüssigers <script>alert('x')</script> & zur Lieferzeit. Bitte rufen Sie Herrn Beispiel an, er ist bis Freitag erreichbar.";
// Scenario per row: [key, state, sent days ago (null = never), sent count, feedback requests, task due offset (false = none), follow-up documents].
// Feedback request: [status or null when open, reason, message, created days ago].
$scenarios = [
	['draft', '100', null, 0, [], false, []],
	['not_sent', '105', null, 0, [], false, []],
	['sent_future', '105', 3, 1, [], false, []],
	['sent_today', '105', 7, 1, [], false, []],
	['sent_overdue', '105', 12, 1, [], false, []],
	['feedback_open', '105', 2, 2, [[null, null, null, 2]], false, []],
	['feedback_open_overdue', '105', 10, 2, [[null, null, null, 10]], false, []],
	['scheduled', '105', 9, 1, [], 5, []],
	['scheduled_today', '105', 9, 1, [], 0, []],
	['scheduled_overdue', '105', 20, 1, [], -3, []],
	['scheduled_undated', '105', 9, 1, [], null, []],
	['interested', '105', 6, 2, [['interested', null, 'Passt grundsätzlich, bitte Termin für Abstimmung vorschlagen.', 5]], false, []],
	['question', '105', 6, 2, [['question', null, $long, 4]], false, []],
	['pending_task', '105', 15, 2, [['pending', null, '', 12]], -1, []],
	['declined', '105', 15, 2, [['declined', 'price', 'Leider deutlich über Budget.', 8]], false, []],
	['followup_draft', '105', 15, 2, [['interested', null, '', 9]], false, ['salesorder' => null]],
	['continued', '105', 30, 1, [], false, ['salesorder' => 'AB-2026-00117']],
	['continued_task', '105', 30, 1, [['interested', null, '', 25]], -2, ['salesorder' => 'AB-2026-00118', 'invoice' => 'RE-2026-00118', 'deliveryorder' => 'LS-2026-00118']],
	['cancelled', '106', 9, 1, [['interested', null, '', 5]], -1, []],
	['not_sent_task', '105', null, 0, [], 4, []],
	['sent_overdue_long', '105', 45, 3, [], false, []],
	['interested_open', '105', 20, 3, [['interested', null, 'Bitte Variante mit R290 anbieten.', 15], [null, null, null, 2]], false, []],
	['sent_resend', '105', 1, 4, [], false, []],
	['question_task', '105', 8, 2, [['question', null, 'Rückruf erbeten.', 3]], 2, []],
	['not_sent_old', '104', null, 0, [], false, []],
];
$fixtureDocuments = ['emailmessage' => [], 'feedback' => [], 'task' => [], 'salesorder' => [], 'invoice' => [], 'deliveryorder' => []];
$feedbackId = 900;
foreach ($adapter->rows['quote'] as $index => &$quoteRow) {
	[$key, $state, $sentAgo, $sentCount, $requests, $taskDue, $documents] = $scenarios[$index % count($scenarios)];
	$number = $key === 'draft' ? null : 26000 + $quoteRow['id'];
	$quoteRow = array_replace($quoteRow, ['quoteid' => $number, 'quotedate' => $day(-35 + $index), 'state' => $state, 'completed' => (int)($state === '105'), 'cancelled' => (int)($state === '106'), 'cid' => $quoteRow['id'], 'fixture_scenario' => $key]);
	if ($sentAgo !== null) $fixtureDocuments['emailmessage'][] = ['documentid' => $quoteRow['id'], 'lastsent' => $day(-$sentAgo) . ' 10:15:00', 'sentcount' => $sentCount];
	// Latest response first, then newer open requests (ORDER BY responded DESC, id DESC).
	$answered = $open = [];
	foreach ($requests as [$status, $reason, $message, $created]) {
		$request = ['id' => ++$feedbackId, 'parentid' => $quoteRow['id'], 'clientid' => 70, 'status' => $status, 'reason' => $reason, 'message' => $message, 'created' => $day(-$created) . ' 09:00:00', 'responded' => $status === null ? null : $day(-$created + 1) . ' 14:30:00'];
		if ($status === null) array_unshift($open, $request); else $answered[] = $request;
	}
	foreach (array_merge($answered, $open) as $request) $fixtureDocuments['feedback'][] = $request;
	if ($taskDue !== false && $number !== null) $fixtureDocuments['task'][] = ['id' => 700 + $quoteRow['id'], 'clientid' => 70, 'quoteid' => $number, 'title' => 'Angebot ' . $number . ' nachfassen: Rückruf beim technischen Einkauf', 'duedate' => $taskDue === null ? null : $day($taskDue), 'responsible' => 42, 'state' => 100, 'created' => $day(-3)];
	foreach ($documents as $table => $documentNumber) $fixtureDocuments[$table][] = ['id' => 800 + $quoteRow['id'], 'clientid' => 70, 'quoteid' => $number, $table . 'id' => $documentNumber, 'state' => $documentNumber === null ? '100' : '105', 'created' => $day(-5)];
}
unset($quoteRow);
foreach ($fixtureDocuments as $table => $tableRows) $adapter->rows[$table] = $tableRows;
