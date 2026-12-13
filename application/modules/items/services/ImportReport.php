<?php

// One bounded, short-lived report per session; the existing import route supplies ACL checks.
class Items_Service_ImportReport
{
	private Zend_Controller_Action $controller;
	private Zend_Session_Namespace $session;
	private array $context;

	public function __construct(Zend_Controller_Action $controller)
	{
		$this->controller = $controller;
		$this->session = new Zend_Session_Namespace('ItemImportReport');
		$this->context = [(int)Zend_Registry::get('Client')['id'], (int)Zend_Registry::get('User')['id'], $controller->getRequest()->getControllerName()];
		if(isset($this->session->report) && ($this->session->report['expires'] < time() || array_slice($this->session->report['context'], 0, 2) !== array_slice($this->context, 0, 2))) $this->clear();
	}

	public function clear(): void { unset($this->session->report); }

	public function show(Items_Service_ImportValidation $validation): void
	{
		$report = $validation->report();
		$token = bin2hex(random_bytes(32));
		$this->session->report = ['context' => $this->context, 'expires' => time() + 900, 'token' => $token, 'data' => $report];
		$this->session->setExpirationSeconds(900, 'report');
		if(isset($report['sheets'])) {
			$groups = self::groups($report['errors']);
			$report['groupCount'] = count($groups);
			$report['groups'] = array_slice($groups, 0, Items_Service_ImportValidation::DISPLAY_ERRORS);
		}
		$report['errors'] = array_slice($report['errors'], 0, Items_Service_ImportValidation::DISPLAY_ERRORS);
		$report['token'] = $token;
		$this->controller->view->importValidation = $report;
		$this->controller->view->importError = $this->controller->view->translate('ITEMS_IMPORT_REPORT_REJECTED');
	}

	public function download(): bool
	{
		$token = $this->controller->getRequest()->getQuery('report', null);
		if($token === null) return false;
		$report = $this->session->report;
		$this->controller->getHelper('viewRenderer')->setNoRender();
		$this->controller->getHelper('layout')->disableLayout();
		$response = $this->controller->getResponse();
		$response->setHeader('Cache-Control', 'private, no-store', true)->setHeader('X-Content-Type-Options', 'nosniff', true);
		if(!is_string($token) || !$report || $this->context[1] <= 0 || $report['context'] !== $this->context || !hash_equals($report['token'], $token)) {
			$response->setHttpResponseCode(403)->setBody('');
			return true;
		}
		$csv = fopen('php://temp', 'w+');
		if($csv === false) throw new RuntimeException('Could not create validation report stream');
		try {
			fwrite($csv, "\xEF\xBB\xBF");
			$translate = fn(string $key, array $args = []) => $this->controller->view->translate($key, $args);
			foreach(['total', 'checked', 'affected', 'errorCount', 'saved'] as $key) self::write($csv, [$translate('ITEMS_IMPORT_REPORT_'.$key), (string)$report['data'][$key]]);
			self::write($csv, [$translate('ITEMS_IMPORT_REPORT_COMPLETENESS'), $translate($report['data']['complete'] ? 'ITEMS_IMPORT_REPORT_COMPLETE' : 'ITEMS_IMPORT_REPORT_INCOMPLETE')]);
			if(isset($report['data']['sheets'])) {
				// Workbook reports add per-worksheet totals and identify every row by worksheet and row number.
				self::write($csv, array_map(static fn($key) => $translate('ITEMS_IMPORT_REPORT_'.$key), ['AREA', 'SHEET', 'total', 'checked', 'affected', 'errorCount', 'skipped', 'COMPLETENESS']));
				foreach($report['data']['sheets'] as $sheet) self::write($csv, [$translate('ITEMS_EXCEL_AREA_'.$sheet['area']), $sheet['sheet'], (string)$sheet['total'], (string)$sheet['checked'], (string)$sheet['affected'], (string)$sheet['errorCount'], (string)$sheet['skipped'], $translate('ITEMS_IMPORT_REPORT_STATUS_'.$sheet['status'])]);
				self::write($csv, array_map(static fn($key) => $translate('ITEMS_IMPORT_REPORT_'.$key), ['SHEET', 'ROW', 'IDENTIFIER', 'FIELD', 'VALUE', 'MESSAGE']));
				foreach($report['data']['errors'] as $error) self::write($csv, [$error['sheet'] ?? '', (string)$error['record'], $error['identifier'], $error['field'], $error['value'], self::message($error, $translate)]);
			} else {
				self::write($csv, array_map(static fn($key) => $translate('ITEMS_IMPORT_REPORT_'.$key), ['RECORD', 'PHYSICAL', 'IDENTIFIER', 'FIELD', 'VALUE', 'MESSAGE']));
				foreach($report['data']['errors'] as $error) self::write($csv, [(string)$error['record'], (string)$error['physicalLine'], $error['identifier'], $error['field'], $error['value'], self::message($error, $translate)]);
			}
			rewind($csv);
			$bytes = stream_get_contents($csv);
			if($bytes === false) throw new RuntimeException('Could not read validation report');
		} finally { fclose($csv); }
		$response->setHeader('Content-Type', 'text/csv; charset=UTF-8', true)->setHeader('Content-Disposition', 'attachment; filename="import-validation.csv"', true)->setBody($bytes);
		return true;
	}

	private static function write($stream, array $values): void
	{
		$values = array_map(static function(string $value): string {
			return preg_match('/^[\s\x00-\x1f\x{FEFF}]*[=+@-]|^[\t\r\n]/u', $value) ? "'".$value : $value;
		}, $values);
		if(fputcsv($stream, $values, ';', '"', '') === false) throw new RuntimeException('Could not write validation report');
	}

	// Equal causes for the same item reference are shown once with all their worksheet rows.
	public static function groups(array $errors): array
	{
		$groups = [];
		foreach($errors as $error) {
			$key = serialize([$error['sheet'] ?? '', $error['reason'], $error['field'], $error['reference'] ?? $error['identifier'], $error['context']]);
			$groups[$key] ??= $error + ['rows' => [], 'values' => [], 'identifiers' => []];
			if($error['record'] > 0) $groups[$key]['rows'][] = (int)$error['record'];
			$groups[$key]['values'][$error['value']] = true;
			$groups[$key]['identifiers'][$error['identifier']] = true;
		}
		return array_values($groups);
	}

	// Compact row list such as "4–7, 12"; at most $limit ranges, the CSV report keeps every row.
	public static function ranges(array $rows, int $limit = 50): array
	{
		$rows = array_values(array_unique($rows));
		sort($rows);
		$ranges = [];
		foreach($rows as $row) {
			$last = count($ranges) - 1;
			if($last >= 0 && $ranges[$last][1] === $row - 1) $ranges[$last][1] = $row;
			else $ranges[] = [$row, $row];
		}
		$text = array_map(static fn($range) => $range[0] === $range[1] ? (string)$range[0] : $range[0].'–'.$range[1], array_slice($ranges, 0, $limit));
		return ['text' => implode(', ', $text), 'more' => count($ranges) > $limit];
	}

	public static function message(array $error, callable $translate): string
	{
		$message = $translate('ITEMS_IMPORT_REASON_'.$error['reason']);
		foreach($error['context'] as $key => $value) $message .= ' '.$translate('ITEMS_IMPORT_CONTEXT_'.$key).': '.$value;
		return $message;
	}
}
