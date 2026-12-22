<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run complete original MVC pages through the existing read-only synthetic fixture.
$symbols = substr_count(file_get_contents(dirname(__DIR__, 2) . '/images/icons/dewawi.svg'), '<symbol ');
$checks = 0;
function dashboardCheck(bool $condition, string $message): void {
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}
$labels = ['de_DE' => ['edit' => 'Bearbeiten', 'view' => 'Anzeigen', 'copy' => 'Kopieren', 'pdf' => 'PDF herunterladen'],
	'en_US' => ['edit' => 'Edit', 'view' => 'View', 'copy' => 'Copy', 'pdf' => 'Download PDF']];
// Row actions per scenario: contacts, items, movements and documents open for editing only with the edit right (else for
// reading), tasks open for editing; documents offer a copy only with the add right and always their PDF.
$expected = [
	'standard' => ['edit' => 27, 'view' => 0, 'copy' => 1, 'pdf' => 1],
	'all' => ['edit' => 28, 'view' => 5, 'copy' => 0, 'pdf' => 5],
	'no-contacts' => ['edit' => 3, 'view' => 5, 'copy' => 0, 'pdf' => 5],
	'no-items' => ['edit' => 26, 'view' => 5, 'copy' => 0, 'pdf' => 5],
	'view-only' => ['edit' => 1, 'view' => 32, 'copy' => 0, 'pdf' => 5],
];
$targets = [['contacts', 'contact'], ['items', 'item'], ['items', 'ledger'], ['tasks', 'task'], ['sales', 'quote'], ['sales', 'salesorder'], ['sales', 'invoice'], ['purchases', 'quoterequest'], ['purchases', 'purchaseorder']];
foreach ($labels as $locale => $label) {
	foreach ($expected as $scenario => $counts) {
		$url = '/?' . http_build_query(['fixture_locale' => $locale, 'fixture_dashboard' => $scenario]);
		$process = proc_open([PHP_BINARY, __DIR__ . '/button-page-integration.php', $url], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$html = stream_get_contents($pipes[1]);
		$errors = stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		dashboardCheck(proc_close($process) === 0 && $errors === '', $locale . '/' . $scenario . ': MVC fixture failed: ' . $errors);
		$dom = new DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
		libxml_clear_errors();
		$xpath = new DOMXPath($dom);
		dashboardCheck($xpath->query('//symbol')->length === $symbols && $xpath->query('//svg[@class="dw-icon-symbols"]')->length === 1, 'Full page symbol bank missing');
		dashboardCheck($xpath->query('//main//button[@name] | //*[@id="content"]//button[@name]')->length === 0, $locale . '/' . $scenario . ': a row button without action target is left');
		foreach ($counts as $action => $count) dashboardCheck($xpath->query('//button[@data-action="' . $action . '"]')->length === $count, $locale . '/' . $scenario . ': ' . $action . ' visibility changed');
		foreach ($xpath->query('//button[@data-action="edit" or @data-action="view" or @data-action="copy" or @data-action="pdf"]') as $button) {
			$action = $button->getAttribute('data-action');
			$module = $button->getAttribute('data-module');
			$controller = $button->getAttribute('data-controller');
			$id = $button->getAttribute('data-id');
			$classes = explode(' ', $button->getAttribute('class'));
			dashboardCheck($button->getAttribute('type') === 'button' && ctype_digit($id), 'Native type or row ID changed');
			dashboardCheck(in_array([$module, $controller], $targets, true), 'Unknown dashboard target ' . $module . '/' . $controller);
			dashboardCheck(!array_diff(['dw-btn', 'dw-btn--icon', $action, 'dw-btn--control', 'dw-btn--sm'], $classes), 'Shared presentation or action class hook missing');
			dashboardCheck($button->getAttribute('aria-label') === $label[$action], 'Translated accessible name changed');
			foreach (['id', 'name', 'value', 'href', 'rel', 'onclick', 'title', 'disabled'] as $attribute) dashboardCheck(!$button->hasAttribute($attribute), 'Unexpected new action attribute: ' . $attribute);
			$svg = $button->getElementsByTagName('svg')->item(0);
			dashboardCheck($svg !== null && $svg->getAttribute('aria-hidden') === 'true' && $svg->getAttribute('focusable') === 'false', 'Decorative SVG missing');
			dashboardCheck($svg->getElementsByTagName('use')->item(0)->getAttribute('href') === '#dw-icon-' . $action, 'Wrong semantic icon for ' . $action);
			$row = $button->parentNode->parentNode->parentNode;
			// The row links open the record the same way as its first button.
			if ($action === 'edit' || $action === 'view') dashboardCheck($xpath->query('.//a[contains(@href,"/' . $module . '/' . $controller . '/' . $action . '/id/' . $id . '")]', $row)->length === 2, 'Button target differs from the row links');
			if ($module === 'sales' || $module === 'purchases') {
				// The fixture's documents carry the number of synthetic contact 3; the links name its record, not the number.
				$contactLinks = $xpath->query('.//a[contains(@href,"/contacts/contact/")]', $row);
				$linked = $scenario !== 'no-contacts' && $scenario !== 'standard';
				dashboardCheck($contactLinks->length === ($linked ? 2 : 0), $locale . '/' . $scenario . ': document contact links changed');
				$contactAction = $scenario === 'view-only' ? 'view' : 'edit';
				foreach ($contactLinks as $link) dashboardCheck(str_ends_with($link->getAttribute('href'), '/contacts/contact/' . $contactAction . '/id/3'), 'Contact link uses the contact number or a forbidden action: ' . $link->getAttribute('href'));
			}
		}
		foreach ($xpath->query('//use[starts-with(@href,"#dw-icon-")]') as $use) dashboardCheck($xpath->query('//symbol[@id="' . substr($use->getAttribute('href'), 1) . '"]')->length === 1, 'Unresolved SVG reference');
	}
}
echo 'PASS: ' . $checks . " dashboard PHP assertions\n";
