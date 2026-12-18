<?php

class DEEC_Pdf
{
	public $document = [];
	public $template = [];
	public $shop = [];
	protected $translator = null;
	protected $locale = null;


	public function getTranslator()
	{
		if ($this->translator) return $this->translator;
		if (class_exists('Zend_Registry') && Zend_Registry::isRegistered('DEEC_Translate')) {
			$this->translator = Zend_Registry::get('DEEC_Translate');
		}

		return $this->translator;
	}

	public function setTranslator(DEEC_Translate $translator): self
	{
		$this->translator = $translator;
		return $this;
	}

	public function translate(string $key, array $args = []): string
	{
		$t = $this->getTranslator();
		if ($t && method_exists($t, 't')) {
			return $t->t($key, $args);
		}
		return $key;
	}

	protected function useDocumentLanguage(array $document, string $module): void
	{
		$locale = DEEC_Translate::normalizeLocale((string)($document['language'] ?? ''), '');
		$this->locale = $locale !== '' ? new Zend_Locale($locale) : null;
		if ($locale === '') return;
		$this->translator = new DEEC_Translate($locale);
		$this->translator->loadModule($module === 'shops' ? 'sales' : $module);
	}

	protected function translateError($code): string
	{
		switch ((string)$code) {
			case 'required':
				return $this->translate('VALIDATION_REQUIRED');
			case 'email':
				return $this->translate('VALIDATION_EMAIL');
			case 'number':
				return $this->translate('VALIDATION_NUMBER');
			case 'min':
				return $this->translate('VALIDATION_MIN');
			case 'max':
				return $this->translate('VALIDATION_MAX');
			case 'pattern':
				return $this->translate('VALIDATION_PATTERN');
			default:
				return $this->translate('VALIDATION_INVALID');
		}
	}

	public function generate(array $request): array
	{
		$payload = $this->buildPayload($request);
		if (!empty($payload['meta']['draft'])) $payload['meta']['overwrite'] = true;
		$file = $this->getOutputFile($payload);

		if (empty($payload['meta']['overwrite']) && $file['exists']) {
			self::assertCompletePdfFile($file['path']);
			if (!empty($payload['meta']['createOriginal'])) throw new RuntimeException('Original PDF path is already occupied');
			return $file;
		}

		if (DEEC_Permission::isDocumentReadonly($payload['meta']['module'], $payload['meta']['controller'], $payload['document'])
			&& empty($request['createOriginal'])) {
			throw new RuntimeException('Original PDF is unavailable');
		}

		$this->bootstrapTcpdf();
		$payload = $this->buildDocumentPayload($payload);

		if (empty($payload['document']['id'])) {
			throw new RuntimeException('Document payload is invalid');
		}

		$pdf = $this->initPdf(
			$this->buildPdfTitle($payload),
			$payload['document'],
			$payload['template']
		);

		$this->renderPayload($pdf, $payload);
		if (!empty($payload['meta']['draft'])) $this->markCopy($pdf, 'DOCUMENTS_DRAFT_MARK');

		return $this->outputPdf($pdf, $payload);
	}

	public function reconstruct(int $id, string $module, string $controller): array
	{
		if (PHP_SAPI !== 'cli' || !DEEC_DocumentArchive::validDocumentType($module, $controller)) throw new RuntimeException('PDF reconstruction is CLI-only');
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		$context = $permission->getObjectContext($id, $module, $controller);
		if (!$context || !$permission->hasPermission($module, $controller, 'view') || !$permission->hasPermission($module, $controller, 'edit')) throw new RuntimeException('PDF reconstruction access denied');
		return $this->renderReconstruction($id, $module, $controller, $context['parent'], $context['clientid']);
	}

	public function correction(array $record): string
	{
		$document = $record['snapshot']['source']['document'];
		$this->translator = new DEEC_Translate((string)($document['language'] ?? ''));
		$this->translator->loadDir('default', dirname(__DIR__, 2) . '/languages/' . $this->translator->getLocale() . '/default');
		$this->bootstrapTcpdf(); $pdf = $this->initPdf($this->translate('CORRECTION_TITLE'));

		$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$identity = 'RB-' . $document['invoiceid'] . '-' . $record['sequence'];
		$issuer = $record['snapshot']['issuer']; $fields = Sales_Service_InvoiceCorrectionService::effective($record);
		$html = '<h1>' . $escape($this->translate('CORRECTION_TITLE')) . '</h1><p><strong>' . $escape($identity) . '</strong><br>';
		$html .= $escape($this->translate('CORRECTION_REFERENCE')) . ': ' . $escape($document['invoiceid'] . ' · ' . $document['invoicedate']) . '<br>';
		$html .= $escape($this->translate('CORRECTION_DATE')) . ': ' . $escape($record['approved'] ?? $record['created']) . '<br>';
		if ($record['previousid']) $html .= $escape($this->translate('CORRECTION_PREVIOUS')) . ': ' . $escape($record['snapshot']['previous_identity']) . '<br>';
		$html .= $escape($this->translate('CORRECTION_ISSUER')) . ': ' . nl2br($escape(implode(', ', array_filter($issuer)))) . '</p>';
		$recipient = []; foreach (['billingname1', 'billingname2', 'billingdepartment', 'billingstreet', 'billingpostcode', 'billingcity'] as $field) $recipient[] = $fields['document.' . $field];
		$recipient[] = $document['billingcountry'];
		$html .= '<p>' . $escape($this->translate('CORRECTION_RECIPIENT')) . ': ' . nl2br($escape(implode(', ', array_filter($recipient)))) . '</p>';
		$html .= '<p>' . $escape($this->translate('DOCUMENT_CHANGES_REASON')) . ': ' . nl2br($escape($record['reason'])) . '</p>';
		$html .= '<p>' . $escape($this->translate('CORRECTION_UNCHANGED_AMOUNTS')) . ' ' . $escape(implode(' / ', [$document['subtotal'], $document['taxes'], $document['total']]) . ' ' . $document['currency']) . '</p>';
		$html .= '<h2>' . $escape($this->translate('CORRECTION_CUMULATIVE')) . '</h2><table border="1" cellpadding="4"><thead><tr>';
		foreach (['CORRECTION_FIELD', 'CORRECTION_ORIGINAL_VALUE', 'CORRECTION_BEFORE', 'CORRECTION_CORRECTED_VALUE'] as $key) $html .= '<th width="25%">' . $escape($this->translate($key)) . '</th>';
		$html .= '</tr></thead><tbody>';
		foreach ($fields as $key => $value) if ($value !== $record['snapshot']['original_fields'][$key] || isset($record['changes'][$key])) {
			$label = $this->translate('CORRECTION_FIELD_' . strtoupper(substr($key, strrpos($key, '.') + 1)));
			if (str_starts_with($key, 'position.')) $label .= ' · #' . explode('.', $key)[1];
			$html .= '<tr><td width="25%">' . $escape($label) . '</td><td width="25%">' . nl2br($escape($record['snapshot']['original_fields'][$key])) . '</td><td width="25%">' . nl2br($escape($record['snapshot']['base_fields'][$key])) . '</td><td width="25%">' . nl2br($escape($value)) . '</td></tr>';
		}
		$html .= '</tbody></table><p>' . $escape($this->translate('CORRECTION_REFERENCE_SCOPE')) . '</p><p>SHA-256: ' . $escape($record['snapshot']['original']['sha256']) . '</p>';
		$pdf->fragment($html);
		if ($record['status'] !== 'approved') $this->markCopy($pdf, 'DOCUMENTS_DRAFT_MARK');
		return $pdf->bytes();
	}

	public function viewingCopy(int $id, string $module, string $controller): array
	{
		$snapshot = DEEC_DocumentReview::viewingSnapshot($id, $module, $controller);
		$result = $this->renderViewingCopy($id, $module, $controller, $snapshot);
		if (DEEC_DocumentReview::viewingSnapshot($id, $module, $controller)['sha256'] !== $snapshot['sha256']) throw new RuntimeException('Stored document changed during viewing');
		return $result;
	}

	private function renderViewingCopy(int $id, string $module, string $controller, array $snapshot): array
	{
		$document = $snapshot['data']['document'];
		$this->useDocumentLanguage(array_replace($document, ['language' => DEEC_Translate::normalizeLocale((string)($document['language'] ?? ''), (string)Zend_Registry::get('Zend_Locale'))]), $module);
		$diagnosis = $this->reconstructionDiagnosis($id, $module, $controller, $snapshot);
		$calculated = $diagnosis['calculated_with_valid_saved_rules'];
		$escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$label = fn(string $key): string => $escape($this->translate($key));
		$missing = $this->translate('DOCUMENTS_COPY_MISSING');
		$numeric = static fn($value): bool => $value !== null && $value !== '' && is_numeric($value) && is_finite((float)$value);
		$text = static function($value) use ($escape, $missing): string {
			$plain = html_entity_decode(strip_tags(preg_replace('~<(?:br\s*/?|/p|/div|/li)>~i', "\n", (string)$value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			return nl2br($escape(trim($plain) === '' ? $missing : $plain));
		};
		$locale = $this->locale ?? Zend_Registry::get('Zend_Locale');
		$number = static fn($value, int $precision = 2): string => $numeric($value) ? Zend_Locale_Format::toNumber($value, ['precision' => $precision, 'locale' => $locale]) : $missing;
		$currency = preg_match('/^[A-Z]{3}$/D', (string)($document['currency'] ?? '')) ? $document['currency'] : $this->translate('DOCUMENTS_COPY_CURRENCY_MISSING');
		$money = static fn($value, ?string $code = null): string => $escape($number($value, $numeric($value) && round((float)$value, 2) != (float)$value ? 4 : 2) . ' ' . ($code ?? $currency));
		$types = ['quote' => 'QUOTE', 'salesorder' => 'SALESORDER', 'invoice' => 'INVOICE', 'deliveryorder' => 'DELIVERY_ORDER', 'creditnote' => 'CREDIT_NOTE', 'reminder' => 'REMINDER', 'quoterequest' => 'QUOTE_REQUEST', 'purchaseorder' => 'PURCHASE_ORDER'];
		$this->bootstrapTcpdf(); $pdf = $this->initPdf($this->translate($types[$controller]));
		$html = '<h1>' . $label($types[$controller]) . ' · ' . $label('DOCUMENTS_RECONSTRUCTED_MARK') . '</h1>';
		if (!empty($document['cancelled']) || (int)($document['state'] ?? 0) === 106) $html .= '<h2>' . $label('DOCUMENTS_CANCELLED') . '</h2>';
		$html .= '<p>' . $label('DOCUMENTS_REVIEW_DOCUMENT_NUMBER') . ': <strong>' . $text(empty($document[$controller . 'id']) ? null : $document[$controller . 'id']) . '</strong><br>';
		$date = (string)($document[$controller . 'date'] ?? '');
		$dateValid = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) && checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4));
		$html .= $label('DOCUMENTS_REVIEW_DOCUMENT_DATE') . ': ' . $text($dateValid ? $date : null) . '</p>';
		$html .= '<h2>' . $label('CORRECTION_RECIPIENT') . '</h2><p>';
		foreach (['billingname1', 'billingname2', 'billingdepartment', 'billingstreet', 'billingpostcode', 'billingcity', 'billingcountry'] as $field) {
			if (in_array($field, ['billingname2', 'billingdepartment'], true) && trim((string)($document[$field] ?? '')) === '') continue;
			$fieldLabel = 'CORRECTION_FIELD_' . strtoupper($field);
			if (trim((string)($document[$field] ?? '')) === '') $html .= ($field === 'billingcountry' ? $label('DOCUMENTS_COPY_COUNTRY') : $label($fieldLabel)) . ': ';
			$html .= $text($document[$field] ?? null) . '<br>';
		}
		$html .= '</p><p>' . $label('DOCUMENTS_COPY_NOTICE') . '</p>';
		foreach (['title', 'subject', 'reference', 'header'] as $field) if (trim((string)($document[$field] ?? '')) !== '') $html .= '<p>' . $text($document[$field]) . '</p>';
		$pdf->fragment($html);
		$positions = array_values(array_filter($snapshot['data']['pos'], static fn(array $position): bool => empty($position['deleted'])));
		usort($positions, static fn(array $left, array $right): int => [(int)$left['ordering'], (int)$left['id']] <=> [(int)$right['ordering'], (int)$right['id']]);
		$pdf->fragment('<h2>' . $label('DOCUMENTS_COPY_POSITIONS') . '</h2><p>' . $label('DOCUMENTS_COPY_DERIVED_NOTICE') . '</p>');
		if (!$positions) $pdf->fragment('<p>' . $label('DOCUMENTS_COPY_POSITIONS_MISSING') . '</p>');
		foreach ($positions as $index => $position) {
			$positionId = (int)$position['id']; $comparison = $diagnosis['positions_reference_without_rules'][$positionId]['valid_saved_rules_comparison'] ?? null;
			$net = $calculated[$positionId]['total'] ?? null;
			$description = '<strong>' . ($index + 1) . '. ' . $text($position['title'] ?? null) . '</strong>';
			if (!empty($position['sku'])) $description .= '<br>' . $label('DOCUMENTS_SKU') . ': ' . $text($position['sku']);
			if (!empty($position['description'])) $description .= '<br>' . $text($position['description']);
			$lineCurrency = (string)($position['currency'] ?? '');
			$quantity = $position['quantity'] ?? null;
			$quantityPrecision = $numeric($quantity) && floor((float)$quantity) == (float)$quantity ? 0 : ($numeric($quantity) && round((float)$quantity, 2) == (float)$quantity ? 2 : 4);
			$html = '<table border="1" cellpadding="5"><tr><td width="100%">' . $description . '</td></tr></table>';
			$html .= '<table cellpadding="4"><tr><td width="25%">' . $label('DOCUMENTS_QUANTITY') . ': ' . $escape($number($quantity, $quantityPrecision)) . ' ' . $text($position['uom'] ?? null) . '</td><td width="35%">' . $label('DOCUMENTS_PRICE_SINGLE') . ': ' . $money($position['price'] ?? null, $lineCurrency !== '' ? $lineCurrency : null) . '</td><td width="40%">' . $label('DOCUMENTS_COPY_DERIVED_NET') . ': ' . $money($net) . '</td></tr></table>';
			$html .= '<p>' . $label('DOCUMENTS_COPY_STORED_POSITION') . ': ' . $money($position['total'] ?? null, $lineCurrency !== '' ? $lineCurrency : null) . '</p>';
			if ($comparison !== null && abs($comparison['difference_to_net']) > 0.000001 && abs($comparison['difference_to_gross']) > 0.000001) $html .= '<p>' . $label('DOCUMENTS_COPY_POSITION_CONFLICT') . '</p>';
			if ($lineCurrency !== '' && $lineCurrency !== ($document['currency'] ?? '')) $html .= '<p>' . $label('DOCUMENTS_COPY_POSITION_CURRENCY_CONFLICT') . ': ' . $text($lineCurrency) . '</p>';
			$pdf->fragment($html);
		}
		$html = '<h2>' . $label('DOCUMENTS_COPY_SAVED_TOTALS') . '</h2><table cellpadding="5">';
		foreach (['subtotal' => 'DOCUMENTS_SUBTOTAL', 'taxes' => 'DOCUMENTS_TAXES', 'total' => 'DOCUMENTS_TOTAL'] as $field => $key) $html .= '<tr><td width="65%">' . $label($key) . '</td><td width="35%" align="right">' . $money($document[$field] ?? null) . '</td></tr>';
		$html .= '</table>';
		$headerDiffers = false;
		foreach ($diagnosis['header'] as $check) if ($check['difference'] !== null && abs($check['difference']) >= 0.005) $headerDiffers = true;
		if ($numeric($document['subtotal'] ?? null) && $numeric($document['taxes'] ?? null) && $numeric($document['total'] ?? null) && abs((float)$document['subtotal'] + (float)$document['taxes'] - (float)$document['total']) >= 0.005) $headerDiffers = true;
		if ($headerDiffers) {
			$html .= '<p>' . $label('DOCUMENTS_COPY_HEADER_CONFLICT') . '</p>';
			if ($calculated !== null) $html .= '<p>' . $label('DOCUMENTS_COPY_HEADER_COMPARISON') . ': ' . $label('DOCUMENTS_SUBTOTAL') . ' ' . $money($calculated['subtotal']) . ' / ' . $label('DOCUMENTS_TAXES') . ' ' . $money($calculated['taxes']['total']) . ' / ' . $label('DOCUMENTS_TOTAL') . ' ' . $money($calculated['total']) . '</p>';
		}
		if ($calculated === null) $html .= '<p>' . $label('DOCUMENTS_COPY_CALCULATION_UNAVAILABLE') . '</p>';
		if (!empty($document['footer'])) $html .= '<p>' . $text($document['footer']) . '</p>';
		$pdf->fragment($html); $this->markCopy($pdf, 'DOCUMENTS_RECONSTRUCTED_MARK');
		return ['bytes' => $pdf->bytes(), 'status' => DEEC_DocumentReview::VIEWING_STATUS, 'snapshot_sha256' => $snapshot['sha256']];
	}

	private function renderReconstruction(int $id, string $module, string $controller, array $document, int $clientId, bool $viewing = false): array
	{
		if (empty($document[$controller . 'id']) || empty($document[$controller . 'date']) || empty($document['currency']) || !DEEC_Permission::isDocumentReadonly($module, $controller, $document)) throw new RuntimeException('Issued document number, date or currency is missing');
		$date = (string)$document[$controller . 'date'];
		if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) throw new RuntimeException('Stored document date is invalid');
		$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller) . 'pos';
		$positions = (new $class())->setClientId($clientId)->getPositions($id);
		if (!count($positions)) throw new RuntimeException('Stored document positions are missing');
		[$calculation, $validation] = $this->validateReconstructionAmounts($document, $positions, $module, $controller, $clientId);
		if ($viewing) {
			foreach ($validation['positions'] as $position) if (!in_array($position['classification'], ['matches_net', 'matches_gross', 'historical_rounding'], true)) throw new RuntimeException('Stored position totals are missing or inconsistent');
			foreach (['billingname1', 'billingstreet', 'billingcity', 'billingcountry'] as $field) if (trim((string)($document[$field] ?? '')) === '') throw new RuntimeException('Stored recipient snapshot is incomplete');
		}
		$payload = $this->buildDocumentPayload(['meta' => ['module' => $module, 'controller' => $controller, 'templateid' => null, 'historical_snapshot' => true], 'document' => $document]);
		$validation['displayed'] = $this->assertReconstructionPayload($payload, $document, $positions, $calculation);
		if (!empty($payload['historical_recipient']['original_comparison_required'])) {
			$validation['warnings'][] = ['code' => 'stored_recipient_snapshot', 'evidence' => $payload['historical_recipient']];
			$validation['original_comparison_required'] = true;
		}
		$this->bootstrapTcpdf();
		$pdf = $this->initPdf($this->buildPdfTitle($payload), $payload['document'], $payload['template']);
		$this->renderPayload($pdf, $payload);
		$this->markCopy($pdf, 'DOCUMENTS_RECONSTRUCTED_MARK');
		return ['bytes' => $pdf->bytes(), 'validation' => $validation, 'dependencies' => $this->renderingDependencies($pdf) + [
			'template' => $payload['template'], 'template_sha256' => hash('sha256', json_encode($payload['template'], JSON_THROW_ON_ERROR)),
			'payload_sha256' => hash('sha256', serialize($payload)),
			'locale' => (string)Zend_Registry::get('Zend_Locale'), 'historical_layout_guaranteed' => false,
			'recipient' => $payload['historical_recipient'] ?? null,
			'notice' => 'Saved document and position amounts; current stored template, master data, images, fonts and translations. Manual comparison required.',
		]];
	}

	public function reconstructDiagnostic(int $id, string $module, string $controller): array
	{
		if (PHP_SAPI !== 'cli' || !DEEC_DocumentArchive::validDocumentType($module, $controller)) throw new RuntimeException('Diagnostic reconstruction is CLI-only');
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		$context = $permission->getObjectContext($id, $module, $controller);
		if (!$context || !$permission->hasPermission($module, $controller, 'view') || !$permission->hasPermission($module, $controller, 'edit')) throw new RuntimeException('Diagnostic reconstruction access denied');
		$identity = ['module' => $module, 'controller' => $controller, 'id' => $id, 'clientid' => $context['clientid'], 'document_number' => (string)($context['parent'][$controller . 'id'] ?? '')];
		$snapshot = DEEC_DocumentReview::snapshot(Zend_Db_Table::getDefaultAdapter(), $identity);
		return $this->renderDiagnostic($id, $module, $controller, $snapshot);
	}

	private function reconstructionDiagnosis(int $id, string $module, string $controller, array $snapshot, bool $viewing = false): array
	{
		$data = $snapshot['data']; $document = $data['document'];
		$identity = ['clientid' => (int)$document['clientid']];
		$numeric = static fn($value): bool => $value !== null && $value !== '' && is_numeric($value) && is_finite((float)$value);
		$issues = []; $incomplete = false; $canCalculate = true; $lines = []; $references = []; $rules = [];
		$issue = static function(string $code, string $field, $stored = null, bool $missing = false) use (&$issues, &$incomplete): void {
			$issues[] = ['code' => $code, 'field' => $field, 'stored' => $stored];
			$incomplete = $incomplete || $missing;
		};
		if ($viewing) $issue('reliable_document_rendering_unavailable', 'rendering', null, true);
		foreach ([$controller . 'id', $controller . 'date', 'currency'] as $field) if (empty($document[$field])) $issue('missing_document_value', $field, $document[$field] ?? null, true);
		$date = (string)($document[$controller . 'date'] ?? '');
		if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) $issue('invalid_document_date', $controller . 'date', $date, true);
		if (!preg_match('/^[A-Z]{3}$/D', (string)($document['currency'] ?? '')) || !isset(Zend_Locale::getTranslationList('nametocurrency', 'en')[$document['currency']])) { $canCalculate = false; $issue('currency_not_reconstructable', 'currency', $document['currency'] ?? null, true); }
		if (!isset($document['taxfree']) || !in_array((string)$document['taxfree'], ['0', '1'], true)) { $canCalculate = false; $issue('unknown_taxfree_basis', 'taxfree', $document['taxfree'] ?? null, true); }
		$client = Zend_Registry::get('Client');
		$matches = empty($document['contactid']) ? [] : Zend_Db_Table::getDefaultAdapter()->fetchCol('SELECT id FROM contact WHERE clientid = ? AND contactid = ? AND deleted = 0', [(int)($client['modules']['contacts'] ?? $identity['clientid']), $document['contactid']]);
		if (count($matches) !== 1) $issue('contact_mapping_unresolved', 'contactid', ['stored' => $document['contactid'], 'matches' => count($matches)], true);
		foreach (['billingname1', 'billingstreet', 'billingcity', 'billingcountry'] as $field) if (empty($document[$field])) $issue('stored_recipient_incomplete', $field, $document[$field] ?? null, true);
		foreach ($data['pos'] as $position) if (empty($position['deleted'])) $lines[(int)$position['id']] = $position;
		if (!$lines) { $canCalculate = false; $issue('stored_positions_missing', 'positions', null, true); }
		foreach ($data['rules'] as $rule) {
			$active = empty($rule['deleted']) && isset($lines[(int)$rule['parentid']]);
			$valid = $numeric($rule['amount']) && (in_array($rule['action'], ['bypercent', 'byfixed', 'topercent', 'tofixed'], true) || (in_array($rule['action'], ['', null], true) && (float)$rule['amount'] === 0.0));
			$rules[] = ['stored' => $rule, 'active_for_calculation' => $active, 'valid' => $valid];
			if ($active && !$valid) { $canCalculate = false; $issue('invalid_saved_price_rule', 'pricerulepos.' . $rule['id'], $rule, true); }
		}
		foreach ($lines as $positionId => $position) {
			foreach (['price', 'quantity', 'taxrate'] as $field) if (!$numeric($position[$field] ?? null) || ($field === 'taxrate' && (float)$position[$field] < 0)) { $canCalculate = false; $issue('position_value_not_reconstructable', 'position.' . $positionId . '.' . $field, $position[$field] ?? null, true); }
			if (!$numeric($position['total'] ?? null)) $issue('stored_position_total_missing_or_invalid', 'position.' . $positionId . '.total', $position['total'] ?? null, true);
			if (!empty($position['currency']) && $position['currency'] !== $document['currency']) { $canCalculate = false; $issue('position_currency_conflict', 'position.' . $positionId . '.currency', $position['currency'], true); }
			$master = (int)($position['masterid'] ?? 0);
			if ($master && (!isset($lines[$master]) || $master === $positionId || !empty($lines[$master]['masterid']) || count(array_filter($rules, static fn(array $rule): bool => $rule['active_for_calculation'] && (int)$rule['stored']['parentid'] === $positionId)))) { $canCalculate = false; $issue('invalid_price_rule_hierarchy', 'position.' . $positionId . '.masterid', $master, true); }
			$net = $numeric($position['price'] ?? null) && $numeric($position['quantity'] ?? null) ? (float)$position['price'] * (float)$position['quantity'] : null;
			if ($net !== null && !is_finite($net)) { $net = null; $canCalculate = false; $issue('arithmetic_overflow', 'position.' . $positionId, null, true); }
			$gross = $net !== null && $numeric($position['taxrate'] ?? null) && (float)$position['taxrate'] >= 0 && isset($document['taxfree']) && in_array((string)$document['taxfree'], ['0', '1'], true) ? $net * (1 + (empty($document['taxfree']) ? (float)$position['taxrate'] : 0) / 100) : null;
			if ($gross !== null && !is_finite($gross)) { $gross = null; $canCalculate = false; $issue('arithmetic_overflow', 'position.' . $positionId . '.gross', null, true); }
			$references[$positionId] = ['basis' => 'arithmetic_only_without_price_rules_not_an_approved_total', 'net' => $net !== null && is_finite($net) ? $net : null, 'gross' => $gross !== null && is_finite($gross) ? $gross : null,
				'stored_total' => $position['total'] ?? null, 'difference_to_net' => $numeric($position['total'] ?? null) && $net !== null ? (float)$position['total'] - $net : null, 'difference_to_gross' => $numeric($position['total'] ?? null) && $gross !== null ? (float)$position['total'] - $gross : null];
		}
		$calculated = null;
		if ($canCalculate) try {
			$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller) . 'pos';
			$calculated = Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->calculate($document, (new $class())->setClientId($identity['clientid'])->getPositions($id), $module, $controller, $identity['clientid'])['row'];
		} catch (Throwable $error) { $calculated = null; $issue('saved_rules_calculation_unavailable', 'calculation', $error->getMessage(), true); }
		if ($calculated !== null) foreach ($lines as $positionId => $position) {
			if (!$numeric($position['total'] ?? null)) continue;
			$comparison = ['stored' => $position['total'], 'calculated_net' => $calculated[$positionId]['total'], 'calculated_gross' => $calculated[$positionId]['gross'],
				'difference_to_net' => round((float)$position['total'] - $calculated[$positionId]['total'], 8), 'difference_to_gross' => round((float)$position['total'] - $calculated[$positionId]['gross'], 8)];
			$references[$positionId]['valid_saved_rules_comparison'] = $comparison;
			if (abs($comparison['difference_to_net']) > 0.000001 && abs($comparison['difference_to_gross']) > 0.000001) $issue('stored_position_total_difference_unresolved', 'position.' . $positionId . '.total', $comparison);
		}
		$header = [];
		foreach (['subtotal', 'taxes', 'total'] as $field) {
			$value = $calculated === null ? null : ($field === 'taxes' ? $calculated['taxes']['total'] : $calculated[$field]);
			$stored = $document[$field] ?? null;
			$delta = $numeric($stored) && $numeric($value) ? round((float)$stored - $value, 8) : null;
			$header[$field] = ['stored' => $stored, 'calculated_with_valid_saved_rules' => $value, 'difference' => $delta];
			if (!$numeric($stored)) $issue('stored_header_value_missing', $field, $stored, true);
			elseif ($delta !== null && abs($delta) > 0.000001) $issue('header_difference_not_accepted_as_rounding', $field, $header[$field]);
		}
		$diagnosis = ['schema_version' => 1, 'incomplete' => $incomplete, 'accounting_basis_verified' => false, 'issues' => $issues, 'header' => $header, 'positions_reference_without_rules' => $references, 'saved_price_rules' => $rules, 'calculated_with_valid_saved_rules' => $calculated];
		return $diagnosis;
	}

	private function renderDiagnostic(int $id, string $module, string $controller, array $snapshot, bool $viewing = false): array
	{
		$diagnosis = $this->reconstructionDiagnosis($id, $module, $controller, $snapshot, $viewing);
		$data = $snapshot['data']; $document = $data['document']; $identity = ['clientid' => (int)$document['clientid']];
		$issues = $diagnosis['issues']; $header = $diagnosis['header'];
		$references = $diagnosis['positions_reference_without_rules']; $rules = $diagnosis['saved_price_rules']; $calculated = $diagnosis['calculated_with_valid_saved_rules'];
		$this->bootstrapTcpdf();
		$pdf = $this->initPdf('Diagnosebeleg zur internen Prüfung');

		$escape = static fn($text): string => htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$value = static fn($item): string => $item === null ? 'NICHT REKONSTRUIERBAR (gespeichert: NULL)' : ($item === '' ? 'NICHT REKONSTRUIERBAR (leer gespeichert)' : (string)$item);
		if ($viewing) $pdf->fragment('<h1>' . $escape($this->translate('DOCUMENTS_STORED_DATA_VIEW')) . '</h1><p>' . $escape($this->translate('DOCUMENTS_RECONSTRUCTED_EXPLANATION')) . '</p><p>' . $escape($this->translate('DOCUMENTS_STORED_DATA_GAPS')) . '</p>');
		$pdf->fragment('<h1>Diagnosebeleg – keine Rechnung / kein Original</h1><p>' . $escape($module . '/' . $controller . ' · ID ' . $id . ' · Mandant ' . $identity['clientid']) . '</p><p>Erzeugt: ' . $escape(gmdate('c')) . '. Historische Datierung und Währung werden nicht ergänzt. Gespeicherte und berechnete Beträge sind getrennt. Keine Differenz wird als zulässige Rundung bestätigt. Leere optionale Felder sind keine erfundenen Werte.</p>');
		foreach (['Fehlende / widersprüchliche Daten' => $issues, 'Kopfsummen: gespeichert / berechnet / Differenz' => $header, 'Arithmetischer Positionsvergleich OHNE Preisregeln – keine freigegebene Grundlage' => $references, 'Gespeicherte Preisregeln mit Prüfstatus' => $rules, 'Vergleichsrechnung mit gültigen gespeicherten Regeln – keine Bestätigung' => $calculated] as $title => $section) {
			$pdf->fragment('<h2>' . $escape($title) . '</h2><pre>' . $escape($section === null ? 'NICHT REKONSTRUIERBAR' : DEEC_DocumentReview::json($section)) . '</pre>');
		}
		foreach (['document' => [$document], 'pos' => $data['pos'], 'posset' => $data['posset']] as $section => $rows) {
			$pdf->fragment('<h2>Gespeicherte Daten: ' . $escape($section) . '</h2>');
			foreach ($rows as $storedRow) {
				$html = '<table border="1" cellpadding="3"><tr><th width="28%">Feld</th><th width="72%">Gespeicherter Wert (unverändert)</th></tr>';
				foreach ($storedRow as $field => $stored) $html .= '<tr><td width="28%">' . $escape($field) . '</td><td width="72%">' . nl2br($escape($value($stored))) . '</td></tr>';
				$pdf->fragment($html . '</table>');
			}
		}
		$this->markCopy($pdf, 'DOCUMENTS_RECONSTRUCTED_MARK');
		return ['bytes' => $pdf->bytes(), 'diagnosis' => $diagnosis, 'snapshot_sha256' => $snapshot['sha256'], 'dependencies' => $this->renderingDependencies($pdf) + ['historical_layout_guaranteed' => false, 'payload_services_used' => false]];
	}

	protected function validateReconstructionAmounts(array $document, $positions, string $module, string $controller, int $clientId): array
	{
		$lines = [];
		$rules = [];
		$priceRule = Zend_Controller_Action_HelperBroker::getStaticHelper('PriceRule');
		foreach ($positions as $position) {
			foreach (['price', 'quantity', 'taxrate'] as $field) if (!isset($position[$field]) || !is_numeric($position[$field]) || !is_finite((float)$position[$field])) throw new RuntimeException('Stored position amounts are incomplete');
			if ($position['total'] !== null && $position['total'] !== '' && (!is_numeric($position['total']) || !is_finite((float)$position['total']))) throw new RuntimeException('Stored position total is invalid');
			if ((float)$position['taxrate'] < 0 || (!empty($position['currency']) && $position['currency'] !== $document['currency'])) throw new RuntimeException('Stored position tax rate or currency is inconsistent');
			$id = (int)$position['id'];
			$lines[$id] = $position;
			$rules[$id] = $priceRule->getPriceRulePositions($module, $controller . 'pos', $id, $clientId);
			foreach ($rules[$id] as $rule) if (!is_numeric($rule['amount']) || !is_finite((float)$rule['amount']) || (!in_array($rule['action'], ['bypercent', 'byfixed', 'topercent', 'tofixed'], true) && !(in_array($rule['action'], ['', null], true) && (float)$rule['amount'] === 0.0))) throw new RuntimeException('Stored position price rule is invalid');
		}
		foreach ($lines as $id => $position) {
			$masterId = (int)$position['masterid'];
			if ($masterId && (!isset($lines[$masterId]) || $masterId === $id || !empty($lines[$masterId]['masterid']) || $rules[$id])) throw new RuntimeException('Stored position master or inherited price rules are inconsistent');
		}
		$calculation = Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->calculate($document, $positions, $module, $controller, $clientId, DEEC_Translate::normalizeLocale((string)($document['language'] ?? ''), (string)Zend_Registry::get('Zend_Locale')));
		$validation = ['schema_version' => 1, 'currency' => $document['currency'], 'rounding_limit' => 0.10, 'header' => [], 'positions' => [], 'warnings' => [], 'original_comparison_required' => false];
		$current = ['subtotal' => $calculation['row']['subtotal'], 'taxes' => $calculation['row']['taxes']['total'], 'total' => $calculation['row']['total']];
		$rawNet = $rawTax = $lineTax = 0.0;
		foreach ($lines as $id => $position) {
			$amounts = $calculation['row'][$id];
			$rate = empty($document['taxfree']) ? (float)$position['taxrate'] : 0.0;
			$net = $amounts['price'] * (float)$position['quantity'];
			$gross = $net * (1 + $rate / 100);
			$rawNet += $net;
			$rawTax += $net * $rate / 100;
			$lineTax += round($amounts['total'] * $rate / 100, 2);
			$stored = $position['total'] !== null && $position['total'] !== '' ? (float)$position['total'] : null;
			$deltaNet = $stored === null ? null : round($stored - $amounts['total'], 8);
			$deltaGross = $stored === null ? null : round($stored - $amounts['gross'], 8);
			$classification = 'historical_position_total_conflict';
			$roundingBasis = null;
			if ($stored === null) $classification = 'stored_total_missing';
			elseif (abs($deltaGross) < 0.000001) $classification = 'matches_gross';
			elseif (abs($deltaNet) < 0.000001) $classification = 'matches_net';
			else {
				// A small difference alone is not evidence of historical rounding.
				$variants = ['unrounded_net' => [$net, 'net', $deltaNet], 'unrounded_gross' => [$gross, 'gross', $deltaGross],
					'rounded_gross' => [round($gross, 2), 'gross', $deltaGross], 'rounded_unit_price_net' => [round($amounts['price'], 2) * (float)$position['quantity'], 'net', $deltaNet]];
				foreach ($variants as $name => [$value, $reference, $difference]) if (abs($stored - $value) < 0.000001 && abs($difference) <= 0.100000001) {
					$classification = 'historical_rounding';
					$roundingBasis = ['variant' => $name, 'value' => $value, 'reference' => $reference, 'difference' => $difference];
					break;
				}
			}
			$masterId = (int)$position['masterid'];
			$ruleSource = $masterId && !empty($lines[$masterId]['pricerulemaster']) ? $masterId : ($masterId ? null : $id);
			$validation['positions'][$id] = ['stored_price' => $position['price'], 'stored_quantity' => $position['quantity'], 'stored_taxrate' => $position['taxrate'], 'stored_total' => $position['total'] ?? null,
				'calculated_price' => $amounts['price'], 'calculated_net' => $amounts['total'], 'calculated_gross' => $amounts['gross'], 'effective_taxrate' => $rate,
				'difference_to_net' => $deltaNet, 'difference_to_gross' => $deltaGross, 'classification' => $classification, 'rounding_basis' => $roundingBasis, 'price_rule_source' => $ruleSource, 'applicable_price_rules' => $ruleSource === null ? [] : $rules[$ruleSource]];
			if ($classification !== 'matches_gross') $validation['warnings'][] = ['code' => $classification, 'positionid' => $id];
			foreach ($rules[$id] as $rule) if (in_array($rule['action'], ['', null], true)) $validation['warnings'][] = ['code' => 'zero_amount_price_rule_without_action', 'positionid' => $id, 'rule' => $rule];
		}
		$variants = ['current' => $current, 'legacy_unrounded' => ['subtotal' => $rawNet, 'taxes' => $rawTax, 'total' => $rawNet + $rawTax],
			'line_rounded_tax' => ['subtotal' => $current['subtotal'], 'taxes' => round($lineTax, 2), 'total' => round($current['subtotal'] + $lineTax, 2)]];
		foreach ($current as $field => $value) {
			if (!isset($document[$field]) || !is_numeric($document[$field]) || !is_finite((float)$document[$field]) || abs((float)$document[$field] - $value) > 0.100000001) throw new RuntimeException('Stored document amounts cannot be reproduced within the historical rounding limit');
			$validation['header'][$field] = ['stored' => $document[$field], 'calculated' => $value, 'difference' => round((float)$document[$field] - $value, 8)];
		}
		if (abs((float)$document['subtotal'] + (float)$document['taxes'] - (float)$document['total']) >= 0.005) throw new RuntimeException('Stored document header is internally inconsistent');
		$basis = null;
		foreach ($variants as $name => $values) {
			$matches = true;
			foreach ($values as $field => $value) if (abs((float)$document[$field] - $value) >= 0.005) $matches = false;
			if ($matches) { $basis = $name; break; }
		}
		if ($basis === null) throw new RuntimeException('Stored document amounts have no reproducible historical rounding basis');
		$validation['header_basis'] = $basis;
		$validation['header_reproduced'] = $variants[$basis];
		if ($basis !== 'current') $validation['warnings'][] = ['code' => 'historical_header_rounding', 'basis' => $basis];
		$validation['original_comparison_required'] = (bool)$validation['warnings'];
		return [$calculation, $validation];
	}

	protected function assertReconstructionPayload(array $payload, array $document, $positions, array $calculation): array
	{
		$currency = Zend_Controller_Action_HelperBroker::getStaticHelper('Currency')->getCurrency($document['currency'], 'USE_SYMBOL', $this->locale ?? Zend_Registry::get('Zend_Locale'));
		$displayed = ['header' => [], 'positions' => [], 'taxgroups' => $payload['document']['taxgroups'] ?? []];
		foreach (['subtotal', 'taxes', 'total'] as $field) {
			$expected = $currency->toCurrency($document[$field]);
			if (($payload['document'][$field] ?? null) !== $expected) throw new RuntimeException('PDF header differs from the stored reconstruction basis');
			$displayed['header'][$field] = $expected;
		}
		$expected = [];
		foreach ($positions as $position) {
			$precision = floor($position['quantity']) == $position['quantity'] ? 0 : (round($position['quantity'], 2) == $position['quantity'] ? 2 : 4);
			$expected[(int)$position['id']] = $calculation['locale'][$position['id']] + ['quantity' => Zend_Locale_Format::toNumber($position['quantity'], ['precision' => $precision, 'locale' => $this->locale ?? Zend_Registry::get('Zend_Locale')]), 'masterid' => (int)$position['masterid']];
		}
		foreach ($payload['positions'] as $position) {
			$id = (int)$position['id'];
			if (!isset($expected[$id])) throw new RuntimeException('PDF position differs from the stored reconstruction basis');
			foreach (['price', 'total', 'quantity'] as $field) if ((string)$position[$field] !== (string)$expected[$id][$field]) throw new RuntimeException('PDF position amount differs from the calculated reconstruction basis');
			if ((int)$position['masterid'] !== $expected[$id]['masterid']) throw new RuntimeException('PDF position hierarchy differs from the stored reconstruction basis');
			$displayed['positions'][$id] = $expected[$id];
			unset($expected[$id]);
		}
		if ($expected) throw new RuntimeException('PDF omits stored positions');
		return $displayed;
	}

	private function renderingDependencies(DEEC_Pdf_Renderer $pdf): array
	{
		return ['renderer_sha256' => hash_file('sha256', __FILE__),
			'native_renderer_sha256' => hash_file('sha256', __DIR__ . '/Pdf/Renderer.php'),
			'pdf_engine' => 'tc-lib-pdf ' . $pdf->getVersion(),
			'fonts_sha256' => hash_file('sha256', dirname(__DIR__) . '/PdfFonts/sources.json')];
	}

	protected function bootstrapTcpdf(): void
	{
		require_once __DIR__ . '/Pdf/Renderer.php';
	}

	protected function markCopy(DEEC_Pdf_Renderer $pdf, string $key): void
	{
		$text = $this->translate($key);
		if ($text === $key) {
			$locale = $this->getTranslator() ? $this->getTranslator()->getLocale() : 'de_DE';
			$texts = require dirname(__DIR__, 2) . '/languages/' . $locale . '/default/document.php';
			$text = $texts[$key];
		}
		$pdf->mark($text);
	}

	protected function buildPayload(array $request): array
	{
		$module = (string)($request['module'] ?? '');
		$controller = (string)($request['controller'] ?? '');
		$documentId = (int)($request['documentId'] ?? 0);
		$output = (string)($request['output'] ?? 'file');
		$templateId = isset($request['templateid']) ? (int)$request['templateid'] : 0;

		if ($module === '' || $controller === '' || $documentId <= 0) {
			throw new InvalidArgumentException('Invalid PDF request');
		}

		$documentDb = $this->getDocumentDb($module, $controller);
		$document = $documentDb->getById($documentId);

		if (!$document) {
			throw new RuntimeException('Document not found');
		}

		$issued = DEEC_Permission::isDocumentReadonly($module, $controller, $document)
			|| !empty($document[$this->getDocumentIdField($controller)]);

		if ($issued && (empty($document['clientid']) || empty($document['contactid']) || empty($document['filename']))) {
			throw new RuntimeException('Issued document storage is incomplete');
		}

		$view = Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->view;
		$archiveModule = $module === 'shops' && $controller === 'quote' ? 'sales' : $module;
		$archiveController = $module === 'shops' && $controller === 'quote' ? 'quote' : $controller;

		return [
			'meta' => [
				'module' => $module,
				'controller' => $controller,
				'documentId' => $documentId,
				'output' => $output,
				'templateid' => $issued ? null : ($templateId ?: null),
				'storage' => $issued ? 'archive' : (string)($request['storage'] ?? 'cache'),
				'overwrite' => !$issued && !empty($request['overwrite']),
				'createOriginal' => !empty($request['createOriginal']),
				'draft' => DEEC_Permission::isDocument($module, $controller) && !$issued,
				'baseUrl' => $view->baseUrl(),
				'archiveModule' => $archiveModule,
				'archiveController' => $archiveController,
			],
			'document' => $document,
			'clientId' => (int)($document['clientid'] ?? 0),
		];
	}

	protected function buildPdfTitle(array $payload): string
	{
		$document = $payload['document'];
		$controller = $payload['meta']['controller'] ?? 'document';

		$title = $this->translate(mb_strtoupper($controller));
		$docIdField = $this->getDocumentIdField($controller);

		return $title . ' ' . ($document[$docIdField] ?? $document['id'] ?? '');
	}

	protected function buildDocumentPayload(array $payload): array
	{
		$module = $payload['meta']['module'];
		$controller = $payload['meta']['controller'];
		$document = $payload['document'];
		$this->useDocumentLanguage($document, $module);

		$options = ['templateid' => $payload['meta']['templateid']];
		if (!empty($payload['meta']['historical_snapshot'])) $options['historical_snapshot'] = true;
		$data = $this->resolveDocumentPayloadData($module, $controller, $document, $options);

		$template = $data['template'] ?? [];
		$resolvedDocument = $data['document'] ?? $document;

		$responsibleUser = [];

		if (!empty($resolvedDocument['responsibleid'])) {
			$users = new Users_Model_DbTable_User();
			$user = $users->getUser((int)$resolvedDocument['responsibleid']);

			if (
				$user &&
				(int)$user['clientid'] === (int)$resolvedDocument['clientid']
			) {
				$responsibleUser = $user;
			}
		}

		return array_merge($payload, [
			'document' => $resolvedDocument,
			'contact' => (array)($data['contact'] ?? []),
			'historical_recipient' => $data['historical_recipient'] ?? null,
			'responsibleUser' => $responsibleUser,
			'clientId' => (int)($resolvedDocument['clientid'] ?? 0),
			'template' => (array)$template,
			'positions' => $data['positions'] ?? [],
			'positionSets' => empty($payload['meta']['historical_snapshot']) ? ($data['positionSets'] ?? []) : [],
			'options' => $data['options'] ?? [],
			'optionSets' => $data['optionSets'] ?? [],
			'attributesByGroup' => $data['attributesByGroup'] ?? [],
			'settings' => $data['settings'],
			'openPrices' => $data['openPrices'] ?? [],
			'optionsChecked' => !empty($data['optionsChecked']),
			'extra' => [
				'items' => $data['items'] ?? [],
				'categories' => $data['categories'] ?? [],
				'media' => $data['media'] ?? [],
				'footers' => $data['footers'] ?? [],
				'calculations' => $data['calculations'] ?? [],
			],
		]);
	}

	protected function resolveDocumentPayloadData(string $module, string $controller, array $document, array $options = []): array
	{
		$serviceClass = ucfirst($module) . '_Service_DocumentPayloadService';

		if (!class_exists($serviceClass)) {
			throw new RuntimeException('Missing payload service: ' . $serviceClass);
		}

		$service = new $serviceClass();

		return $service->build($document, $controller, $options);
	}

	protected function renderPayload(DEEC_Pdf_Renderer $pdf, array $payload): void
	{
		$pdf->render($payload, fn($key) => $this->translate($key));
	}

	private function initPdf($title, array $document = [], array $template = [])
	{
		$resources = [];
		if (!empty($document['clientid'])) {
			$owner = (string)(int)$document['clientid'];
			$resources[] = $this->buildClientMediaPath((int)$owner);
			$resources[] = BASE_PATH.'/files/uploads/'.$owner[0].'/'.($owner[1] ?? '0').'/'.$owner;
		}
		$resources[] = dirname(__DIR__).'/Leaflet/images';
		if (!empty($template['logo'])) {
			$logos = realpath(BASE_PATH . '/files/images');
			$logo = realpath(BASE_PATH . '/files/images/' . $template['logo']);
			if ($logo && $logos && str_starts_with($logo, $logos . DIRECTORY_SEPARATOR)) $resources[] = $logo;
		}
		$resources = array_values(array_filter(array_map('realpath', $resources)));
		return new DEEC_Pdf_Renderer((string)$title, $resources, $resources);
	}

	protected function outputPdf(DEEC_Pdf_Renderer $pdf, array $payload): array
	{
		$file = $this->getOutputFile($payload);
		$this->mkdirp(dirname($file['path']));
		if (!empty($payload['meta']['createOriginal']) && $file['exists']) throw new RuntimeException('Original PDF path is already occupied');

		if (!empty($payload['meta']['overwrite'])) {
			self::writePdfBytes($pdf->bytes(), $file['path']);
		} elseif (!$file['exists']) {
			$tempFile = tempnam(dirname($file['path']), '.pdf-');
			if ($tempFile === false) throw new RuntimeException('Could not create temporary PDF file');

			try {
				self::writePdfBytes($pdf->bytes(), $tempFile);
				self::assertCompletePdfFile($tempFile);
				$this->publishPdfFile($tempFile, $file, $payload, 'render');
			} finally {
				if (is_file($tempFile)) unlink($tempFile);
			}
		}

		clearstatcache(true, $file['path']);
		$file['exists'] = is_file($file['path']);
		self::assertCompletePdfFile($file['path']);
		if (!empty($payload['meta']['createOriginal'])) {
			$file['publication'] = lstat($file['path']);
			$file['sha256'] = hash_file('sha256', $file['path']);
		}

		return $file;
	}

	private static function assertCompletePdfBytes(string $bytes): void
	{
		if (!str_starts_with($bytes, '%PDF-') || !str_ends_with(rtrim($bytes), '%%EOF')) throw new RuntimeException('PDF output is incomplete');
	}

	public static function sendPdfBytes(string $bytes, string $filename): void
	{
		self::assertCompletePdfBytes($bytes);
		$name = rawurlencode(basename($filename));
		header('Content-Type: application/pdf');
		header('Cache-Control: private, must-revalidate, post-check=0, pre-check=0, max-age=1');
		header('Pragma: public');
		header('Content-Disposition: attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . $name);
		header('Content-Transfer-Encoding: binary');
		if (empty($_SERVER['HTTP_ACCEPT_ENCODING'])) header('Content-Length: ' . strlen($bytes));
		echo $bytes;
	}

	public static function writePdfBytes(string $bytes, string $path): void
	{
		self::assertCompletePdfBytes($bytes);
		$stream = fopen($path, 'wb');
		if (!$stream) throw new RuntimeException('PDF staging file could not be opened');
		try {
			$length = strlen($bytes);
			for ($offset = 0; $offset < $length; $offset += $written) {
				$written = fwrite($stream, substr($bytes, $offset, 1048576));
				if ($written === false || $written === 0) throw new RuntimeException('PDF staging write failed');
			}
			if (!fflush($stream)) throw new RuntimeException('PDF staging flush failed');
		} finally { fclose($stream); }
	}

	protected function publishPdfFile(string $tempFile, array $file, array $payload, string $source): void
	{
		if (!chmod($tempFile, 0666 & ~umask())) throw new RuntimeException('PDF permissions could not be set');
		$stream = fopen($tempFile, 'r+b');
		if (!$stream) throw new RuntimeException('PDF staging file could not be opened');
		try { if (!fflush($stream) || (function_exists('fsync') && !fsync($stream))) throw new RuntimeException('PDF staging sync failed'); }
		finally { fclose($stream); }

		// Publish the complete PDF without replacing a concurrent writer's file.
		if (@link($tempFile, $file['path'])) {
			error_log('Stored document PDF: ' . $payload['meta']['module'] . '/' . $payload['meta']['controller']
				. ' id=' . $payload['document']['id'] . ' clientid=' . $payload['clientId'] . ' source=' . $source);
			return;
		}

		clearstatcache(true, $file['path']);
		if (!empty($payload['meta']['createOriginal'])) throw new RuntimeException('Original PDF publication conflict');
		self::assertCompletePdfFile($file['path']);
	}

	public static function assertCompletePdfFile(string $path): void
	{
		clearstatcache(true, $path);
		if (!is_file($path) || !is_readable($path) || filesize($path) < 12) {
			throw new RuntimeException('PDF file is incomplete');
		}
		$handle = @fopen($path, 'rb');
		if (!$handle) throw new RuntimeException('PDF file is incomplete');
		try {
			$header = fread($handle, 5);
			$length = filesize($path);
			fseek($handle, max(0, $length - 2048));
			$tail = stream_get_contents($handle);
		} finally {
			fclose($handle);
		}
		if ($header !== '%PDF-' || !str_ends_with(rtrim((string)$tail), '%%EOF')) {
			throw new RuntimeException('PDF file is incomplete');
		}
	}

	protected function getOutputFile(array $payload): array
	{
		$output = $payload['meta']['output'] ?? 'file';
		$storage = $payload['meta']['storage'] ?? 'cache';
		$document = $payload['document'];
		$baseUrl = $payload['meta']['baseUrl'] ?? '';
		$module = $payload['meta']['module'] ?? 'document';
		$controller = $payload['meta']['controller'] ?? 'document';
		$archiveModule = $payload['meta']['archiveModule'] ?? $module;
		$archiveController = $payload['meta']['archiveController'] ?? $controller;
		$clientId = (int)($payload['clientId'] ?? 0);
		$contactId = (int)($document['contactid'] ?? 0);

		$filename = !empty($document['filename'])
			? $document['filename']
			: ($controller . '_' . $document['id'] . '.pdf');

		if (!DEEC_Emailattachment::validFilename($filename)) {
			throw new RuntimeException('Invalid PDF filename');
		}

		$relativeDir = '';
		$dirAbs = '';
		$dirUrl = '';
		$fileAbsOverride = null;

		if ($storage === 'archive' && $clientId > 0 && $contactId > 0) {
			$archive = new DEEC_DocumentArchive(BASE_PATH);
			$archivePath = $archive->path($clientId, $archiveModule, $archiveController, (int)$document['id'], 'pdf');
			DEEC_Emailattachment::checkPath($archivePath);
			$relativeDir = dirname($archive->relativePath($clientId, $archiveModule, $archiveController, (int)$document['id'], 'pdf')) . '/';
			$dirAbs = dirname($archivePath) . '/';
			$dirUrl = $baseUrl . '/' . $archiveModule . '/' . $archiveController . '/download/id/' . (int)$document['id'] . '/';
			$fileAbsOverride = $archivePath;
		} else {
			$safeModule = preg_replace('/[^a-z0-9_-]+/i', '_', $module);
			$safeController = preg_replace('/[^a-z0-9_-]+/i', '_', $controller);
			$relativeDir = $safeModule . '/' . $safeController . '/' . $clientId . '/' . (int)$document['id'] . '/';
			$dirAbs = BASE_PATH . '/cache/document/' . $relativeDir;
			$dirUrl = $baseUrl . '/cache/document/' . $relativeDir;
		}

		$fileAbs = $fileAbsOverride ?? $dirAbs . $filename;
		DEEC_Emailattachment::checkPath($fileAbs);
		$fileUrl = $storage === 'archive' ? rtrim($dirUrl, '/') : $dirUrl . rawurlencode($filename);
		clearstatcache(true, $fileAbs);

		return [
			'path' => $fileAbs,
			'url' => $fileUrl,
			'filename' => $filename,
			'output' => $output,
			'storage' => $storage,
			'exists' => is_file($fileAbs),
		];
	}

	private function mkdirp($dir)
	{
		if (!is_dir($dir)) @mkdir($dir, 0775, true);
	}

	protected function getDocumentIdField(string $controller): string
	{
		return $controller . 'id';
	}

	protected function getDocumentDateField(string $controller): string
	{
		return $controller . 'date';
	}

	protected function getDocumentDb($module, string $controller)
	{
		$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller);
		return new $class();
	}

	private function buildClientMediaPath(int $clientId): string
	{
		$dir1 = substr((string)$clientId, 0, 1);
		$dir2 = (strlen((string)$clientId) > 1) ? substr((string)$clientId, 1, 1) : '0';

		return BASE_PATH . '/media/' . $dir1 . '/' . $dir2 . '/' . $clientId . '/images/';
	}
}
