<?php

class DEEC_Pdf
{
	public $document = [];
	public $template = [];
	public $shop = [];
	protected $translator = null;
	protected $locale = null;

	/*public function Header()
	{
		if ($this->page <= 1 || empty($this->document)) return;

		// Top title
		$this->SetFont('freesansb', 'B', 11);
		$this->SetXY(15, 12);
		$this->Cell(120, 6, mb_strtoupper($this->document['title'] ?? 'ANGEBOT', 'UTF-8'), 0, 1, 'L', false, '', 1);

		// Info line
		$nr = $this->document['documentid'] ?? '';
		$date = isset($this->document['documentdate']) ? (new DateTime($this->document['documentdate']))->format('d.m.Y') : '';
		$cid = $this->document['contactid'] ?? '';

		$this->SetFont('freesans', '', 9);
		$this->SetXY(15, 18);
		$line = "Angebotsnummer: {$nr} Angebotsdatum: {$date} Kundennummer: {$cid}";
		$this->Cell(170, 6, $line, 0, 1, 'L', false, '', 1);

		// Logo
		$website = !empty($template['website']) ? $template['website'] : ($shop['website'] ?? '');
		$this->addLogo(145, 10, 50, $website, $template, $pdf);

		// small separator line
		$this->SetLineWidth(0.1);
		$this->Line(15, 26, 195, 26);
		$this->SetY(30);
	}

	public function Footer()
	{
		// page numbers centered
		$this->SetY(-15);
		$this->SetFont('freesans', '', 8);
		$this->Cell(0, 10, sprintf('Seite %d / %d', $this->getAliasNumPage(), $this->getAliasNbPages()), 0, 0, 'C');
	}*/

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
		$pdf->SetFont('dejavusans', '', 9);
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
		$pdf->writeHTML($html);
		if ($record['status'] !== 'approved') $this->markCopy($pdf, 'DOCUMENTS_DRAFT_MARK');
		return $pdf->Output('', 'S');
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
		$this->bootstrapTcpdf(); $pdf = $this->initPdf($this->translate($types[$controller])); $pdf->SetFont('dejavusans', '', 9);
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
		$pdf->writeHTML($html);
		$positions = array_values(array_filter($snapshot['data']['pos'], static fn(array $position): bool => empty($position['deleted'])));
		usort($positions, static fn(array $left, array $right): int => [(int)$left['ordering'], (int)$left['id']] <=> [(int)$right['ordering'], (int)$right['id']]);
		$pdf->writeHTML('<h2>' . $label('DOCUMENTS_COPY_POSITIONS') . '</h2><p>' . $label('DOCUMENTS_COPY_DERIVED_NOTICE') . '</p>');
		if (!$positions) $pdf->writeHTML('<p>' . $label('DOCUMENTS_COPY_POSITIONS_MISSING') . '</p>');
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
			$pdf->writeHTML($html);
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
		$pdf->writeHTML($html); $this->markCopy($pdf, 'DOCUMENTS_RECONSTRUCTED_MARK');
		return ['bytes' => $pdf->Output('', 'S'), 'status' => DEEC_DocumentReview::VIEWING_STATUS, 'snapshot_sha256' => $snapshot['sha256']];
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
		return ['bytes' => $pdf->Output('', 'S'), 'validation' => $validation, 'dependencies' => [
			'template' => $payload['template'], 'template_sha256' => hash('sha256', json_encode($payload['template'], JSON_THROW_ON_ERROR)),
			'payload_sha256' => hash('sha256', serialize($payload)), 'renderer_sha256' => hash_file('sha256', __FILE__),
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
		$pdf->SetFont('dejavusans', '', 8);
		$escape = static fn($text): string => htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$value = static fn($item): string => $item === null ? 'NICHT REKONSTRUIERBAR (gespeichert: NULL)' : ($item === '' ? 'NICHT REKONSTRUIERBAR (leer gespeichert)' : (string)$item);
		if ($viewing) $pdf->writeHTML('<h1>' . $escape($this->translate('DOCUMENTS_STORED_DATA_VIEW')) . '</h1><p>' . $escape($this->translate('DOCUMENTS_RECONSTRUCTED_EXPLANATION')) . '</p><p>' . $escape($this->translate('DOCUMENTS_STORED_DATA_GAPS')) . '</p>');
		$pdf->writeHTML('<h1>Diagnosebeleg – keine Rechnung / kein Original</h1><p>' . $escape($module . '/' . $controller . ' · ID ' . $id . ' · Mandant ' . $identity['clientid']) . '</p><p>Erzeugt: ' . $escape(gmdate('c')) . '. Historische Datierung und Währung werden nicht ergänzt. Gespeicherte und berechnete Beträge sind getrennt. Keine Differenz wird als zulässige Rundung bestätigt. Leere optionale Felder sind keine erfundenen Werte.</p>');
		foreach (['Fehlende / widersprüchliche Daten' => $issues, 'Kopfsummen: gespeichert / berechnet / Differenz' => $header, 'Arithmetischer Positionsvergleich OHNE Preisregeln – keine freigegebene Grundlage' => $references, 'Gespeicherte Preisregeln mit Prüfstatus' => $rules, 'Vergleichsrechnung mit gültigen gespeicherten Regeln – keine Bestätigung' => $calculated] as $title => $section) {
			$pdf->writeHTML('<h2>' . $escape($title) . '</h2><pre>' . $escape($section === null ? 'NICHT REKONSTRUIERBAR' : DEEC_DocumentReview::json($section)) . '</pre>');
		}
		foreach (['document' => [$document], 'pos' => $data['pos'], 'posset' => $data['posset']] as $section => $rows) {
			$pdf->writeHTML('<h2>Gespeicherte Daten: ' . $escape($section) . '</h2>');
			foreach ($rows as $storedRow) {
				$html = '<table border="1" cellpadding="3"><tr><th width="28%">Feld</th><th width="72%">Gespeicherter Wert (unverändert)</th></tr>';
				foreach ($storedRow as $field => $stored) $html .= '<tr><td width="28%">' . $escape($field) . '</td><td width="72%">' . nl2br($escape($value($stored))) . '</td></tr>';
				$pdf->writeHTML($html . '</table>');
			}
		}
		$this->markCopy($pdf, 'DOCUMENTS_RECONSTRUCTED_MARK');
		return ['bytes' => $pdf->Output('', 'S'), 'diagnosis' => $diagnosis, 'snapshot_sha256' => $snapshot['sha256'], 'dependencies' => ['renderer_sha256' => hash_file('sha256', __FILE__), 'historical_layout_guaranteed' => false, 'payload_services_used' => false]];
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

	protected function bootstrapTcpdf(): void
	{
		require_once BASE_PATH . '/library/Tcpdf/config/tcpdf_config.php';
		require_once BASE_PATH . '/library/Tcpdf/tcpdf.php';
	}

	protected function markCopy(TCPDF $pdf, string $key): void
	{
		$text = $this->translate($key);
		if ($text === $key) {
			$locale = $this->getTranslator() ? $this->getTranslator()->getLocale() : 'de_DE';
			$texts = require dirname(__DIR__, 2) . '/languages/' . $locale . '/default/document.php';
			$text = $texts[$key];
		}
		$pdf->SetAutoPageBreak(false);
		for ($page = 1; $page <= $pdf->getNumPages(); $page++) {
			$pdf->setPage($page);
			$pdf->SetFont('dejavusans', 'B', $page === 1 ? 12 : 10);
			$pdf->SetTextColor(45, 45, 45);
			$pdf->SetDrawColor(150, 150, 150);
			$pdf->SetLineWidth(0.15);
			$pdf->SetXY(15, 1);
			$pdf->Cell($pdf->getPageWidth() - 30, 9, $text, 1, 0, 'C', false, '', 1);
		}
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

	protected function renderPayload(TCPDF $pdf, array $payload): void
	{
		$document = $payload['document'];
		if(($payload['meta']['module'] ?? '') === 'shops') $document['contactid'] = '';
		$template = $payload['template'];
		$positions = $payload['positions'];
		$options = $payload['options'];
		$optionSets = $payload['optionSets'];
		$attributesByGroup = $payload['attributesByGroup'];
		$media = $payload['extra']['media'] ?? [];
		$settings = $payload['settings'];
		$responsibleUser = $payload['responsibleUser'] ?? [];
		$clientId = (int)($payload['clientId'] ?? 0);
		$controller = (string)($payload['meta']['controller'] ?? '');
		$website = !empty($template['website']) ? $template['website'] : '';
		$mediaPath = $this->buildClientMediaPath($clientId);

		$pages = [];

		if (!empty($settings['showCover'])) {
			$coverY = $this->renderCoverAndMeta($pdf, $document, $template, $controller, $payload['contact'] ?? []);

			$before = $pdf->getPage();
			$this->renderProductDescription($pdf, $positions, $payload['extra']['items'] ?? []);
			if($pdf->getPage() > $before) $pages['product_start'] = $before + 1;

			if (!empty($settings['showIncludedOptions'])) {
				$before = $pdf->getPage();
				$this->renderIncludedOptions($pdf, $positions, $options, $optionSets);
				if($pdf->getPage() > $before) {
					$pages['options_start'] = $before + 1;
					$pages['options_end'] = $pdf->getPage();
				}
			}
		} else {
			$this->renderCompactHeader($pdf, $document, $template, $controller, $website, $payload['contact'] ?? []);
		}

		$pages['offer_start'] = $pdf->getPage() + (!empty($settings['showCover']) ? 1 : 0);
		$this->renderPositions($pdf, $document, $positions, $options, $optionSets, $attributesByGroup, $media, $mediaPath, $settings, !empty($settings['showCover']), $payload['positionSets'] ?? []);
		$pages['offer_end'] = $pdf->getPage();

		if (!empty($settings['showTotals']) || !empty($settings['showFooter'])) {
			$pages['terms_start'] = $pdf->getPage();
			if (!empty($settings['showPrices'])) $this->renderPositionSetSummary($pdf, $payload['positionSets'] ?? []);
			$this->renderTotalsAndFooter($pdf, $document, $positions, $template, $settings);
			$pages['terms_end'] = $pdf->getPage();
		}

		if (!empty($settings['showOptions'])) {
			$before = $pdf->getPage();
			$this->renderOptions($pdf, $positions, $options, $optionSets);
			if($pdf->getPage() > $before) {
				$pages['options_start'] = $pages['options_start'] ?? $before + 1;
				$pages['options_end'] = $pdf->getPage();
			}
		}

		if (!empty($settings['showImages'])) {
			$before = $pdf->getPage();
			$this->renderImages($pdf, $positions, $media, $mediaPath);
			if($pdf->getPage() > $before) {
				$pages['images_start'] = $before + 1;
				$pages['images_end'] = $pdf->getPage();
			}
		}

		if (!empty($settings['showCover'])) {
			$this->renderTableOfContentsOnCover($pdf, $document, $template, $coverY, $pages, $settings, $responsibleUser);
			if(!empty($settings['showImages'])) $this->renderCoverImage($pdf, $positions, $media, $mediaPath);
		}

		if (!empty($settings['showHeader'])) {
			$this->renderHeaderFooter($pdf, $document, $template, $website, $controller, $payload['extra']['footers'] ?? []);
		}
	}

	private function initPdf($title, array $document = [], array $template = [])
	{
		$pdf = new Tcpdf(PDF_PAGE_ORIENTATION, PDF_UNIT, PDF_PAGE_FORMAT, true, 'UTF-8', false);
		$pdf->document = $document;
		$pdf->template = $template;

		$pdf->SetCreator(PDF_CREATOR);
		$pdf->SetTitle($title);
		$pdf->setPrintHeader(false);
		$pdf->setPrintFooter(false);
		$pdf->SetMargins(15, 30, 15);
		$pdf->SetAutoPageBreak(true, 28);
		$pdf->SetDisplayMode('real', 'OneColumn');
		$pdf->AddPage();
		return $pdf;
	}

	protected function outputPdf(TCPDF $pdf, array $payload): array
	{
		$file = $this->getOutputFile($payload);
		$this->mkdirp(dirname($file['path']));
		if (!empty($payload['meta']['createOriginal']) && $file['exists']) throw new RuntimeException('Original PDF path is already occupied');

		if (!empty($payload['meta']['overwrite'])) {
			$pdf->Output($file['path'], 'F');
		} elseif (!$file['exists']) {
			$tempFile = tempnam(dirname($file['path']), '.pdf-');
			if ($tempFile === false) throw new RuntimeException('Could not create temporary PDF file');

			try {
				$pdf->Output($tempFile, 'F');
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

	private function renderCompactHeader(TCPDF $pdf, array $document, array $template, string $controller, string $website = '', array $contact = [])
	{
		$docIdField = $this->getDocumentIdField($controller);
		$docDateField = $this->getDocumentDateField($controller);

		$documentId = $document[$docIdField] ?? '';
		$documentDate = $this->formatDate($document[$docDateField] ?? null);
		$deliveryDate = $this->formatDate($document['deliverydate'] ?? null);
		$vatin = $document['vatin'] ?? '';
		$customerId = $document['contactid'] ?? '';
		$salesPerson = $document['responsible'] ?? '';

		$x = 20;

		// Logo
		$this->addLogo(145, 10, 50, $website, $template, $pdf);

		// Info box top right
		$pdf->SetY(40);
		$pdf->setCellPaddings(0, 0, 0, 0);
		$pdf->SetFont('freesans', '', 9);

		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_' . mb_strtoupper($controller) . '_ID'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(55, 5, ($documentId ?: ' - - - - - '), 0, 'L', false, 1, 160);

		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_' . mb_strtoupper($controller) . '_DATE'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(55, 5, ($documentDate ?: ' - - - - - '), 0, 'L', false, 1, 160);

		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_CUSTOMER_ID'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(55, 5, ($customerId ?: ' - - - - - '), 0, 'L', false, 1, 160);

		if (!empty($vatin)) {
			$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_VATIN'), 0, 'L', false, 0, 130);
			$pdf->MultiCell(84, 5, $vatin, 0, 'L', false, 1, 160);
		}
		if (!empty($deliveryDate)) {
			$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_DELIVERY_DATE'), 0, 'L', false, 0, 130);
			$pdf->MultiCell(55, 5, $deliveryDate, 0, 'L', false, 1, 160);
		}

		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_SALES_PERSON'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(55, 5, ($salesPerson ?: ' - - - - - '), 0, 'L', false, 1, 160);

		// Optional shipping address block
		if (!empty($document['shippingname1']) || !empty($document['shippingstreet']) || !empty($document['shippingcity'])) {
			$pdf->ln(2);
			$pdf->SetFont('freesansb', 'B', 9);
			$pdf->MultiCell(55, 5, $this->translate('DOCUMENTS_SHIPPING_ADDRESS') . ':', 0, 'L', false, 1, 130);

			$pdf->SetFont('freesans', '', 9);

			$shippingLines = [];
			if (!empty($document['shippingname1'])) {
				$shippingLines[] = $document['shippingname1'];
			}
			if (!empty($document['shippingname2'])) {
				$shippingLines[] = $document['shippingname2'];
			}
			if (!empty($document['shippingdepartment'])) {
				$shippingLines[] = $document['shippingdepartment'];
			}
			if (!empty($document['shippingstreet'])) {
				$shippingLines[] = $document['shippingstreet'];
			}

			$cityLine = trim(($document['shippingpostcode'] ?? '') . ' ' . ($document['shippingcity'] ?? ''));
			if ($cityLine !== '') {
				$shippingLines[] = $cityLine;
			}

			if (!empty($document['shippingcountry'])) {
				$shippingLines[] = $this->translate($document['shippingcountry']);
			}

			if (!empty($document['shippingphone'])) {
				$shippingLines[] = $this->translate('DOCUMENTS_PHONE') . ': ' . $document['shippingphone'];
			}

			$pdf->MultiCell(55, 4.5, implode("\n", $shippingLines), 0, 'L', false, 1, 130);
		}

		// Title
		$pdf->SetXY($x, 25);
		$pdf->SetFont('freesansb', 'B', 15);
		$pdf->MultiCell(100, 0, mb_strtoupper($this->translate(mb_strtoupper($controller)), 'UTF-8'), 0, 'L', false, 1);

		// Letterhead
		$pdf->SetXY($x, 50);
		$pdf->SetFont('freesans', '', 7);
		$address = $template['company'] ?? '';
		$pdf->MultiCell(70, 4, $address, 'B', 'L', false, 1, $x);
		$pdf->ln(4);

		// Billing address
		if (!empty($contact) || !empty($document['billingname1'])) {
			$pdf->SetFont('freesans', '', 10);
			if (!empty($document['billingname1'])) {
				$pdf->MultiCell(70, 0, $document['billingname1'], 0, 'L', false, 1, $x);
			}
			if (!empty($document['billingname2'])) {
				$pdf->MultiCell(70, 0, $document['billingname2'], 0, 'L', false, 1, $x);
			}
			if (!empty($document['billingdepartment'])) {
				$pdf->MultiCell(70, 0, $document['billingdepartment'], 0, 'L', false, 1, $x);
			}
			if (!empty($document['billingstreet'])) {
				$pdf->MultiCell(70, 0, $document['billingstreet'], 0, 'L', false, 1, $x);
			}

			$billingCityLine = trim(($document['billingpostcode'] ?? '') . ' ' . ($document['billingcity'] ?? ''));
			if ($billingCityLine !== '') {
				$pdf->MultiCell(70, 0, $billingCityLine, 0, 'L', false, 1, $x);
			}

			if (!empty($document['billingcountry'])) {
				$pdf->MultiCell(70, 0, $this->translate($document['billingcountry']), 0, 'L', false, 1, $x);
			}
		}

		$pdf->ln(12);

		// Offer ID
		if (!empty($document['quoteid'])) {
			$info = $this->translate('DOCUMENTS_QUOTE_ID_%s_FROM_%s');
			$info = sprintf($info, $document['quoteid'], $document['quotedate']);

			$pdf->SetFont('freesansb', 'B', 9);
			$pdf->MultiCell(175, 0, $info, 0, 'L', false, 1, $x);
			$pdf->ln(2);
		}

		// Sales Order ID
		if (!empty($document['salesorderid'])) {
			$info = $this->translate('DOCUMENTS_SALES_ORDER_ID_%s_FROM_%s');
			$info = sprintf($info, $document['salesorderid'], $document['salesorderdate']);

			$pdf->SetFont('freesansb', 'B', 9);
			$pdf->MultiCell(175, 0, $info, 0, 'L', false, 1, $x);
			$pdf->ln(2);
		}

		// Header
		if (!empty($document['header'])) {
			$pdf->SetFont('freesansb', '', 8);
			$pdf->MultiCell(175, 0, $document['header'], 0, 'L', false, 1, $x, '', true, 0, true);
			$pdf->ln(2);
		}
	}

	/**
	 * Renders the first page: headline, meta box (id/date/customer/etc),
	 * letterhead, billing/shipping address, subject/reference, intro text.
	 */
	private function renderCoverAndMeta(TCPDF $pdf, array $document, array $template, $controller, array $contact = [])
	{
		$docIdField = $this->getDocumentIdField($controller);
		$documentId = $document[$docIdField] ?? '';
		$docDateField = $this->getDocumentDateField($controller);
		$documentDate = $this->formatDate($document[$docDateField]);
		$delivery = $this->formatDate($document['deliverydate']);
		$vatin = $document['vatin'] ?? '';
		$salesPerson = $document['responsible'] ?? '';

		// “IMPORTANT INFORMATION” box on top-right
		$pdf->SetY(40);
		$pdf->setCellPaddings(0, 0, 0, 0);
		$pdf->SetFont('freesans', '', 9);

		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_' . mb_strtoupper($controller) . '_ID'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(40, 5, ($documentId ?: ' - - - - - '), 0, 'L', false, 1, 160);

		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_' . mb_strtoupper($controller) . '_DATE'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(28, 5, ($documentDate ?: ' - - - - - '), 0, 'L', false, 1, 160);

		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_CUSTOMER_ID'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(28, 5, ($document['contactid'] ?? ''), 0, 'L', false, 1, 160);

		if (!empty($vatin)) {
			$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_VATIN'), 0, 'L', false, 0, 130);
			$pdf->MultiCell(84, 5, $vatin, 0, 'L', false, 1, 160);
		}
		if (!empty($delivery)) {
			$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_DELIVERY_DATE'), 0, 'L', false, 0, 130);
			$pdf->MultiCell(84, 5, $delivery, 0, 'L', false, 1, 160);
		}
		$pdf->MultiCell(30, 5, $this->translate('DOCUMENTS_SALES_PERSON'), 0, 'L', false, 0, 130);
		$pdf->MultiCell(84, 5, $salesPerson, 0, 'L', false, 1, 160);
		$pdf->ln(8);
		$yTop = $pdf->GetY();

		// Headline
		$x = $pdf->GetX()+5;
		$pdf->SetFont('freesansb', 'B', 15);
		$pdf->MultiCell(0, 0, mb_strtoupper($this->translate(mb_strtoupper($controller)), 'UTF-8'), 0, 'L', false, 1, $x, 20);
		$pdf->ln(22);

		// Letterhead (company address line)
		$pdf->SetFont('freesans', '', 7);
		$address = $template['company'] ?? '';
		$pdf->MultiCell(70, 4, $address, 'B', 'L', false, 1, $x);
		$pdf->ln(4);
		$pdf->SetFont('freesans', '', 10);

		// Billing address block
		if (!empty($contact) || !empty($document['billingname1'])) {
			$pdf->MultiCell(70, 0, ($document['billingname1'] ?? ''), 0, 'L', false, 1, $x);
			if (!empty($document['billingname2'])) $pdf->MultiCell(70, 0, $document['billingname2'], 0, 'L', false, 1, $x);
			if (!empty($document['billingdepartment'])) $pdf->MultiCell(70, 0, $document['billingdepartment'], 0, 'L', false, 1, $x);
			if (!empty($document['billingstreet'])) $pdf->MultiCell(70, 0, $document['billingstreet'], 0, 'L', false, 1, $x);

			$line = trim(($document['billingpostcode'] ?? '').' '.($document['billingcity'] ?? ''));
			if ($line !== '') $pdf->MultiCell(70, 0, $line, 0, 'L', false, 1, $x);

			$country = $document['billingcountry'] ?? '';
			if ($country) $country = $this->translate($country);
			if ($country) $pdf->MultiCell(70, 0, $country, 0, 'L', false, 1, $x);

			$pdf->ln(20);
			if ($yTop > $pdf->GetY()) $pdf->SetY($yTop);
		}

		// Subject / reference / intro
		$pdf->SetFont('freesans', 'B', 12);
		if (!empty($document['subject'])) $pdf->MultiCell(165, 0, $this->translate('QUOTES_SUBJECT') . ': ' . $document['subject'], 0, 'L', false, 1, 20, '', true, 0);
		if (!empty($document['reference'])) $pdf->MultiCell(165, 0, $this->translate('QUOTES_REFERENCE') . ': ' . $document['reference'], 0, 'L', false, 1, 20, '', true, 0);
		$pdf->SetFont('freesans', '', 10);
		$pdf->MultiCell(165, 0, '', 0, 'L', false, 1, 20, '', true, 0);
		$pdf->MultiCell(165, 0, '', 0, 'L', false, 1, 20, '', true, 0);

		// Short intro (optional – keep it brief)
		$intro = !empty($template['intro'])
				? $template['intro']
				: 'Vielen Dank für Ihre Anfrage. Im Anhang finden Sie unser Angebot.';
		$pdf->MultiCell(100, 0, $intro, 0, 'L', false, 1, 20, '', true, 0);
		$pdf->ln(2);

		// Optional cover logo
		$website = $template['website'] ?? '';
		$this->addLogo(145, 10, 50, $website, $template, $pdf);

		// Return a Y coordinate to start the TOC (a bit lower than current Y)
		return max($pdf->GetY() + 8, 90);
	}

	private function renderCoverImage(TCPDF $pdf, $positions, array $media, string $mediaPath): void
	{
		$pdf->setPage(1);

		foreach ($positions as $position) {
			if ((int)$position->masterid !== 0 || empty($position->itemid)) {
				continue;
			}

			$itemId = (int)$position->itemid;

			if (empty($media[$itemId])) {
				continue;
			}

			foreach ($media[$itemId] as $image) {
				$url = is_array($image)
					? ($image['url'] ?? '')
					: ($image->url ?? '');

				if ($url === '') {
					continue;
				}

				$file = $mediaPath . $url;

				if (!is_file($file)) {
					continue;
				}

				$pdf->Image($file, 120, 110, 85, 0, '', '', 'N');

				return;
			}
		}
	}

	private function renderProductDescription(TCPDF $pdf, $positions, array $items)
	{
		if (!count($positions)) return;

		$first = null;
		foreach ($positions as $p) {
			if ((int)$p->masterid === 0) {
				$first = $p;
				break;
			}
		}

		if (!$first || empty($first->itemid)) return;

		$item = $items[(int)$first->itemid] ?? null;

		if (!$item || empty($item['shopdescription'])) {
			return;
		}

		$pdf->AddPage();
		$pdf->SetFont('freesansb', 'B', 15);

		$title = trim((string)($first->title ?? ''));
		if (!empty($first->sku)) {
			$title = $first->sku . ' ' . $title;
		}

		$pdf->MultiCell(0, 0, ($title ?: 'Produkt'), 0, 'L', false, 1, '', '');
		$pdf->ln(4);

		$pdf->SetFont('freesans', '', 9);

		$desc = trim((string)$item['shopdescription']);
		if ($desc !== '') {
			$pdf->MultiCell(180, 0, $desc, 0, 'L', false, 1, '', '', true, 0, true);
		}
	}

	/**
	 * Page "Eigenschaften und bereits inkludierte Ausstattung …"
	 * Lists ONLY options whose price == 0 for each top-level position.
	 */
	private function renderIncludedOptions(TCPDF $pdf, $positions, $options, $optionSets)
	{
		if (!count($positions)) return;

		// First: check if there is any included option at all
		$hasIncluded = false;
		foreach ($positions as $p) {
			if (empty($options[$p->id]) || !empty($p->masterid)) continue;
			foreach ($optionSets[$p->id] as $set) {
				foreach ($options[$p->id][$set->id] as $opt) {
					if ($this->isIncludedOption($opt)) { $hasIncluded = true; break 3; }
				}
			}
		}
		if (!$hasIncluded) return;

		// Start a new page
		$pdf->AddPage();

		foreach ($positions as $p) {
			if (!empty($p->masterid)) continue; // only main positions
			if (empty($options[$p->id])) continue;

			// Collect included options for this position
			$hasForPos = false;
			foreach ($optionSets[$p->id] as $set) {
				foreach ($options[$p->id][$set->id] as $opt) {
					if ($this->isIncludedOption($opt)) { $hasForPos = true; break 2; }
				}
			}
			if (!$hasForPos) continue;

			// Section headline per position
			$pdf->SetFont('freesans', 'B', 13);
			$pdf->MultiCell(
				175, 0,
				'Eigenschaften und bereits inkludierte Ausstattung für ' . ($p->sku ?: '') . ' ' . ($p->title ?: ''),
				0, 'L', false, 1, '', '', true, 0
			);

			// Option sets and included options
			foreach ($optionSets[$p->id] as $set) {
				if ($pdf->getY() > 250) $pdf->AddPage();

				// (optional) set title – original template had this commented out
				// $pdf->SetFont('freesans', 'B', 10);
				// $pdf->MultiCell(145, 0, $set->title, 0, 'L', false, 1, '', '', true, 0);

				$pdf->SetFont('freesans', '', 9);
				foreach ($options[$p->id][$set->id] as $opt) {
					if (!$this->isIncludedOption($opt)) continue;

					// SKU
					$pdf->MultiCell(15, 0, ($opt->sku ?? ''), 0, 'L', false, 0, '', '', true, 0);
					// Title (bold)
					$pdf->SetFont('freesans', 'B', 9);
					$pdf->MultiCell(130, 0, ($opt->title ?? ''), 0, 'L', false, 0, '', '', true, 0);
					// Right label
					$pdf->SetFont('freesans', '', 9);
					$pdf->MultiCell(30, 0, $this->translate('DOCUMENTS_OPTION_INCLUDED'), 0, 'R', false, 1, 160, '', true, 0);

					// Description (optional)
					if (!empty($opt->description)) {
						$pdf->MultiCell(120, 0, $opt->description, 0, 'L', false, 1, 30, '', true, 0);
					}
				}
			}

			// Separator
			$pdf->MultiCell(0, 5, ' ', 'B', 'L', false, 1, '', $pdf->getY()-2, true, 0);
			$pdf->setY($pdf->getY() + 2);
		}
	}

	/**
	 * Draws the main positions table (header + rows).
	 * Expects a Traversable/array of positions with fields: id, sku, title, description, price, quantity, uom, image (optional).
	 */
	private function renderPositions(TCPDF $pdf, array $document, $positions, $options, $optionSets, $attributesByGroup = [], $media, $mediaPath, array $settings = [], bool $startOnNewPage = true, array $positionSets = [])
	{
		$settings = array_merge([
			'showPrices' => true,
			'showDiscounts' => false,
			'showOptions' => true,
			'showAttributes' => true,
			'showPositionImages' => true,
		], $settings);

		if (!count($positions) && !$positionSets) {
			return;
		}

		if ($startOnNewPage) {
			$pdf->AddPage();
			if(!empty($document['header'])) {
				$pdf->SetFont('freesans', '', 9);
				$pdf->MultiCell(175, 0, $document['header'], 0, 'L', false, 1, 15, '', true, 0, true);
				$pdf->ln(4);
			}
		}

		$pdf->setCellPaddings(1, 0, 0, 0);
		$pdf->SetFont('freesansb', 'B', 8);

		$this->positionsHeader($pdf, $settings);

		$pdf->SetFont('freesans', '', 9);

		$positionsArray = [];
		$children = [];

		foreach ($positions as $p) {
			$positionsArray[$p->id] = $p;
			$masterId = (int)($p->masterid ?? 0);
			if (!isset($children[$masterId])) {
				$children[$masterId] = [];
			}
			$children[$masterId][] = $p->id;
		}

		$mainIndex = 1;

		$groups = [0 => $positions];
		if ($positionSets) {
			$groups = array_fill_keys(array_keys($positionSets), []);
			foreach ($positions as $position) {
				if (!empty($position->masterid)) continue;
				$setId = (int)$position->possetid;
				if (!array_key_exists($setId, $groups)) throw new RuntimeException('Invalid PDF position set');
				$groups[$setId][] = $position;
			}
		}

		foreach ($groups as $setId => $groupPositions) {
			if ($positionSets) $this->renderPositionSetTitle($pdf, $setId, $positionSets[$setId], $settings);
			foreach ($groupPositions as $p) {
				if ((int)$p->masterid !== 0) {
					continue;
				}

				$imageFile = null;

				if (!empty($settings['showPositionImages'])) {
					$imageFile = $this->getPositionImage($p, $media, $mediaPath);
				}

				list($descX, $descWidth) = $this->drawPositionRow(
					$pdf,
					$p,
					(string)$mainIndex,
					$settings,
					false,
					$imageFile
				);

				if (!empty($settings['showAttributes']) && isset($attributesByGroup[$p->id])) {
					$this->renderAttributesForPosition($pdf, $attributesByGroup[$p->id], $descX, $descWidth);
				}

				if (!empty($settings['showOptions'])) {
					$this->renderIncludedOptionsForPosition(
						$pdf,
						$p,
						$options,
						$optionSets,
						$descX,
						$descWidth
					);
				}

				$childIndex = 1;
				if (!empty($children[$p->id])) {
					foreach ($children[$p->id] as $childId) {
						if (empty($positionsArray[$childId])) {
							continue;
						}

						$this->drawPositionRow(
							$pdf,
							$positionsArray[$childId],
							$mainIndex . '.' . $childIndex,
							$settings,
							true
						);

						$childIndex++;
					}
				}

				$pdf->MultiCell(0, 5, ' ', 'B', 'L', false, 1, '', $pdf->getY() - 2, true, 0);
				$pdf->ln(1);

				$mainIndex++;
			}
			if ($positionSets && !empty($settings['showPrices'])) {
				$this->renderPositionSetAmount($pdf, $this->translate('DOCUMENTS_GROUP_SUBTOTAL'), $positionSets[$setId]['subtotal']);
			}
		}
	}

	private function renderPositionSetTitle(TCPDF $pdf, int $setId, array $set, array $settings): void
	{
		$title = $setId === 0 ? $this->translate('DOCUMENTS_UNGROUPED') : ($set['title'] !== '' ? $set['title'] : $this->translate('DOCUMENTS_POSITION_SET'));
		$pdf->SetFont('freesansb', 'B', 10);
		$height = $pdf->getStringHeight(180, $title) + 3;
		// Keep the heading with the beginning of its first position, even for long groups.
		if ($pdf->GetY() + $height + 18 > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
			$pdf->AddPage();
			$this->positionsHeader($pdf, $settings);
			$pdf->SetFont('freesansb', 'B', 10);
		}
		$pdf->MultiCell(180, 0, $title, 0, 'L', false, 1, 15);
		$pdf->ln(2);
		$pdf->SetFont('freesans', '', 9);
	}

	private function renderPositionSetAmount(TCPDF $pdf, string $title, string $amount): void
	{
		$pdf->SetFont('freesans', '', 9);
		$height = max(6, $pdf->getStringHeight(140, $title), $pdf->getStringHeight(40, $amount));
		if ($pdf->GetY() + $height > $pdf->getPageHeight() - $pdf->getBreakMargin()) $pdf->AddPage();
		$y = $pdf->GetY();
		$pdf->MultiCell(140, $height, $title, 0, 'L', false, 0, 15, $y);
		$pdf->MultiCell(40, $height, $amount, 0, 'R', false, 1, 155, $y);
	}

	private function renderPositionSetSummary(TCPDF $pdf, array $sets): void
	{
		if (count(array_filter(array_keys($sets))) < 2) return;
		$pdf->SetFont('freesansb', 'B', 10);
		if ($pdf->GetY() + 20 > $pdf->getPageHeight() - $pdf->getBreakMargin()) $pdf->AddPage();
		$pdf->MultiCell(180, 0, $this->translate('DOCUMENTS_GROUP_SUMMARY'), 0, 'L', false, 1, 15);
		foreach ($sets as $setId => $set) {
			$title = $setId === 0 ? $this->translate('DOCUMENTS_UNGROUPED') : ($set['title'] !== '' ? $set['title'] : $this->translate('DOCUMENTS_POSITION_SET'));
			$this->renderPositionSetAmount($pdf, $title, $set['subtotal']);
		}
		$pdf->ln(3);
	}

	private function renderAttributesForPosition(TCPDF $pdf, array $sets, $xLeft, $width)
	{
		if (!$sets) return;

		$lineGap = 2;

		$pdf->setCellPaddings(0, 0, 0, 0); // remove extra padding

		foreach ($sets as $set) {
			// Top margin before a set
			$pdf->SetY($pdf->GetY() + 2);

			$title = $set['title'] ?? '';
			$desc = $set['description'] ?? '';
			$attrs = $set['attributes'] ?? [];

			if ($title !== '') {
				$pdf->SetFont('freesans', 'B', 9);
				$pdf->MultiCell($width, 0, $title, 0, 'L', false, 1, $xLeft, '', true, 0);
			}

			if ($desc !== '') {
				$pdf->SetFont('freesans', '', 9);
				$pdf->MultiCell($width, 0, $desc, 0, 'L', false, 1, $xLeft, '', true, 0);
			}

			if ($attrs) {
				$pdf->SetFont('freesans', '', 9);
				foreach ($attrs as $a) {
					$title = trim((string)($a['title'] ?? ''));
					$value = trim((string)($a['description'] ?? ''));

					if ($value === '') {
						continue;
					}

					if (strpos($value, '|') !== false) {
						$listItems = array_filter(array_map('trim', explode('|', $value)));

						$pdf->SetFont('freesansb', 'B', 9);
						$pdf->MultiCell($width, 4, $title.':', 0, 'L', false, 1, $xLeft, '', true, 0);

						$pdf->SetFont('freesans', '', 9);

						foreach ($listItems as $listItem) {
							$pdf->MultiCell($width - 5, 4, '• '.$listItem, 0, 'L', false, 1, $xLeft + 5, '', true, 0);
						}
					} else {
						$line = $title.': '.$value;

						$pdf->MultiCell($width, 4, '– '.$line, 0, 'L', false, 1, $xLeft, '', true, 0);
					}
				}
			}

			// small gap to next set
			$pdf->SetY($pdf->GetY() + $lineGap);
		}
	}

	private function renderIncludedOptionsForPosition(TCPDF $pdf, $position, $options, $optionSets, $xLeft, $width): void
	{
		$positionId = $position->id ?? null;

		if (!$positionId || empty($options[$positionId]) || empty($optionSets[$positionId])) {
			return;
		}

		$hasIncludedOptions = false;

		foreach ($optionSets[$positionId] as $set) {
			if (empty($options[$positionId][$set->id])) {
				continue;
			}

			foreach ($options[$positionId][$set->id] as $opt) {
				if ($this->isIncludedOption($opt)) {
					$hasIncludedOptions = true;
					break 2;
				}
			}
		}

		if (!$hasIncludedOptions) {
			return;
		}

		$pdf->SetY($pdf->GetY() + 2);
		$pdf->SetFont('freesansb', 'B', 9);
		$pdf->MultiCell($width, 4, $this->translate('DOCUMENTS_OPTION_INCLUDED') . ':', 0, 'L', false, 1, $xLeft, '', true, 0);

		foreach ($optionSets[$positionId] as $set) {
			if (empty($options[$positionId][$set->id])) {
				continue;
			}

			foreach ($options[$positionId][$set->id] as $opt) {
				if (!$this->isIncludedOption($opt)) {
					continue;
				}

				$sku = trim((string)($opt->sku ?? ''));
				$title = trim((string)($opt->title ?? ''));
				$description = trim((string)($opt->description ?? ''));

				$line = trim($sku . ' ' . $title);

				if ($line === '') {
					continue;
				}

				$pdf->SetFont('freesans', '', 9);
				$pdf->MultiCell($width, 4, '– ' . $line, 0, 'L', false, 1, $xLeft, '', true, 0);

				if ($description !== '') {
					$pdf->SetFont('freesans', '', 8);
					$pdf->MultiCell($width - 5, 4, $description, 0, 'L', false, 1, $xLeft + 5, '', true, 0);
				}
			}
		}
	}

	/**
	 * “Optionen” section like your old `options()` function.
	 * Lists ONLY non-included options (price != 0) per position and per option set.
	 */
	private function renderOptions(TCPDF $pdf, $positions, $options, $optionSets)
	{
		if (!count($positions)) return;

		// Make a list of SKUs already present as base positions (to avoid duplicates)
		$baseSkus = [];
		foreach ($positions as $p) $baseSkus[] = $p->sku;

		// Decide if we need a page at all and add the header box
		$needsPage = false;
		foreach ($positions as $p) {
			if (empty($options[$p->id]) || !empty($p->masterid)) continue;
			foreach ($optionSets[$p->id] as $set) {
				foreach ($options[$p->id][$set->id] as $opt) {
					if (!$this->isIncludedOption($opt) && !$this->isSkuInList($opt->sku ?? '', $baseSkus)) {
						$needsPage = true; break 3;
					}
				}
			}
		}
		if (!$needsPage) return;

		$pdf->AddPage();
		$pdf->SetFont('freesans', 'B', 9);
		$pdf->setCellPaddings(1, 2, 1, 2);
		$pdf->MultiCell(175, 0, str_repeat('-', 163), 0, 'L', false, 1, '', '', true, 0);
		$pdf->MultiCell(
			175, 0,
			"Folgende Ausstattungen und Funktionen die nicht im Angebot enthalten sind können je nach Bedarf und Einsatzzweck der Maschine zusätzlich bestellt werden. Die Basismaschine in der Grundausstattung ist einsatzfähig und betriebsbereit.",
			0, 'L', false, 1, '', '', true, 0
		);
		$pdf->MultiCell(175, 0, str_repeat('-', 163), 0, 'L', false, 1, '', '', true, 0);
		$pdf->setCellPaddings(1, 1, 1, 1);

		// Now list per position and per set
		foreach ($positions as $p) {
			if (!empty($p->masterid) || empty($options[$p->id])) continue;

			$pdf->SetFont('freesans', 'B', 10);
			$pdf->MultiCell(
				175, 0,
				'Optionale Ausstattung für ' . ($p->sku ?: '') . ' ' . ($p->title ?: ''),
				0, 'L', false, 1, '', '', true, 0
			);

			foreach ($optionSets[$p->id] as $set) {
				if ($pdf->getY() > 250) $pdf->AddPage();

				// Set heading row: title + “- optional -”
				$pdf->SetFont('freesans', 'B', 10);
				$pdf->MultiCell(145, 0, ($set->title ?? ''), 0, 'L', false, 0, '', '', true, 0);
				$pdf->MultiCell(30, 0, "- optional -", 0, 'R', false, 1, '', '', true, 0);

				// Set contents
				$pdf->SetFont('freesans', '', 9);
				foreach ($options[$p->id][$set->id] as $opt) {
					// Skip included (0) and duplicates that are actually base positions
					if ($this->isIncludedOption($opt)) continue;
					if ($this->isSkuInList($opt->sku ?? '', $baseSkus)) continue;

					$displayPrice = $this->renderableOptionPrice($opt->price);

					// SKU
					$pdf->MultiCell(15, 0, ($opt->sku ?? ''), 0, 'L', false, 0, '', '', true, 0);
					// Title
					$pdf->MultiCell(130, 0, ($opt->title ?? ''), 0, 'L', false, 0, '', '', true, 0);
					// Price (right aligned)
					$pdf->MultiCell(30, 0, $displayPrice, 0, 'R', false, 1, 160, '', true, 0);

					// Description
					if (!empty($opt->description)) {
						$pdf->MultiCell(120, 0, $opt->description, 0, 'L', false, 1, 30, '', true, 0);
					}
				}
			}

			// Separator
			$pdf->MultiCell(0, 5, ' ', 'B', 'L', false, 1, '', $pdf->getY()-2, true, 0);
			$pdf->setY($pdf->getY() + 2);
		}
	}

	/**
	 * Totals box + footer page with terms/conditions.
	 * $template may carry a 'footer' HTML block.
	 */
	private function renderTotalsAndFooter(TCPDF $pdf, array $document, $positions, array $template, array $settings = [])
	{
		if (!empty($settings['showPrices'])) {
			$this->ensureSpaceForTotalBox($pdf, $document);
			$yAfterBox = $this->totalBox($pdf, $document);
		}

		$footerHtml = $document['footer'] ?? ($template['footer'] ?? '');
		if(empty($settings['showFooter']) || trim((string)$footerHtml) === '') return;

		if(isset($yAfterBox)) $pdf->SetY($yAfterBox + 4);
		$margins = $pdf->getMargins();
		$width = $pdf->getPageWidth() - $margins['left'] - $margins['right'];
		$pdf->SetFont('freesans', '', 9);
		$pdf->MultiCell($width, 0, $footerHtml, 0, 'L', false, 1, $margins['left'], '', true, 0, true);
		$pdf->ln(4);
	}

	private function ensureSpaceForTotalBox(TCPDF $pdf, array $document): void
	{
		$neededHeight = $this->getTotalBoxHeight($document);
		$currentY = $pdf->GetY();

		$pageHeight = $pdf->getPageHeight();
		$bottomMargin = 28; // align with auto page break / footer reserve
		$usableBottom = $pageHeight - $bottomMargin;

		if (($currentY + $neededHeight) > $usableBottom) {
			$pdf->AddPage();
		}
	}

	private function getTotalBoxHeight(array $document): float
	{
		$height = 18; // subtotal + taxes + total
		$height += max(0, count($document['taxgroups'] ?? []) - 1) * 6;

		if (!empty($document['prepayment_raw']) && !empty($document['balance'])) {
			$height += 12; // prepayment + balance
		}

		return $height;
	}

	private function renderImages(TCPDF $pdf, $positions, array $media, string $mediaPath): void
	{
		if (!count($positions)) {
			return;
		}

		foreach ($positions as $position) {
			if ((int)$position->masterid !== 0 || empty($position->itemid)) {
				continue;
			}

			$itemId = (int)$position->itemid;

			if (empty($media[$itemId])) {
				continue;
			}

			foreach ($media[$itemId] as $image) {
				$url = is_array($image)
					? ($image['url'] ?? '')
					: ($image->url ?? '');

				$title = is_array($image)
					? ($image['title'] ?? '')
					: ($image->title ?? '');

				if ($url === '') {
					continue;
				}

				$file = $mediaPath . $url;

				if (!is_file($file)) {
					continue;
				}

				$pdf->AddPage();
				$pdf->ln(4);

				$pdf->SetFont('freesansb', 'B', 11);
				$pdf->MultiCell(108, 0, $title, 0, 'L', false, 1, '', '', true, 0);

				$pdf->SetFont('freesansb', '', 9);
				$pdf->MultiCell(
					108,
					0,
					$this->translate('DOCUMENTS_ILLUSTRATION_SIMILAR'),
					0,
					'L',
					false,
					1,
					'',
					'',
					true,
					0
				);

				$pdf->ln(4);
				$pdf->Image($file, 20, '', 165, 0, '', '', 'N');
			}
		}
	}

	private function renderTableOfContentsOnCover(TCPDF $pdf, array $document, array $template, $yStart, array $pages, $settings, $responsibleUser)
	{
		$pdf->setPage(1);
		$pdf->SetY($yStart);
		$pdf->SetFont('freesansb', 'B', 12);
		$pdf->MultiCell(100, 0, $this->translate('DOCUMENTS_TOC_TITLE'), 0, 'L', false, 1, 20, '', true, 0);
		$pdf->SetFont('freesans', '', 10);
		foreach(['product' => 'DOCUMENTS_TOC_PRODUCT_DESCRIPTION', 'offer' => 'DOCUMENTS_TOC_SALES_OFFER', 'terms' => 'DOCUMENTS_TOC_TERMS', 'options' => 'DOCUMENTS_TOC_OPTIONS', 'images' => 'DOCUMENTS_TOC_IMAGES'] as $section => $label) {
			if(!isset($pages[$section.'_start'])) continue;
			$start = $pages[$section.'_start'];
			$end = $pages[$section.'_end'] ?? $start;
			$this->tocLine($pdf, $this->translate($label), $start === $end ? $start : $start.'-'.$end);
		}

		$this->renderResponsibleContact($pdf, $document, $responsibleUser);
	}

	private function renderHeaderFooter(TCPDF $pdf, $document, $template, $website, $controller, $footers)
	{
		$i = 1;
		$lastPage = $pdf->getNumPages();
		for ($i = 1; $i <= $lastPage; $i++) {
			$pdf->setPage($i);

			// extra info only from page 2 on
			if ($i >= 2) {
				$pdf->SetY(20);
				$this->addPageInfoLine($pdf, $document, $controller);

				// Logo
				$website = !empty($template['website']) ? $template['website'] : ($website ?? '');
				$this->addLogo(150, 10, 45, $website, $template, $pdf);
			}

			$pdf->SetAutoPageBreak(false);
			$this->renderPageFooterColumns($pdf, $footers);

			// page numbers (manual footer)
			$pdf->SetY(284);
			$pdf->SetFont('freesans', 'I', 8);
			$pdf->Cell(0, 10, $this->translate('DOCUMENTS_PAGE').' '.$i.' / '.$lastPage, 0, 0, 'C');
		}
	}

	private function renderPageFooterColumns(TCPDF $pdf, $footers = []): void
	{
		if (empty($footers)) {
			return;
		}

		$grouped = [];
		foreach ($footers as $footer) {
			$column = (int)($footer['column'] ?? 0);
			if ($column <= 0) {
				continue;
			}

			if (!isset($grouped[$column])) {
				$grouped[$column] = [
					'width' => (float)($footer['width'] ?? 0),
					'lines' => [],
				];
			}

			$text = trim((string)($footer['text'] ?? ''));
			if ($text !== '') {
				$grouped[$column]['lines'][] = $text;
			}
		}

		if (empty($grouped)) {
			return;
		}

		ksort($grouped);

		$startX = 10;
		$startY = 273;
		$gap = 1;

		$pdf->SetFont('freesans', '', 7);
		$pdf->setCellPaddings(0, 0, 0, 0);

		foreach ($grouped as $column => $data) {
			$width = !empty($data['width']) ? (float)$data['width'] : 40;
			$text = implode("\n\n", $data['lines']);

			if ($text === '') {
				$startX += $width + $gap;
				continue;
			}

			$pdf->MultiCell(
				$width,
				3.5,
				$text,
				0,
				'L',
				false,
				1,
				$startX,
				$startY,
				true,
				0
			);

			$startX += $width + $gap;
		}
	}

	private function tocLine(TCPDF $pdf, string $label, $pageText)
	{
		$pdf->MultiCell(60, 0, $label, 0, 'L', false, 0, 20, '', true, 0);
		$pdf->MultiCell(30, 0, "(Seite {$pageText})", 0, 'R', false, 1, 80, '', true, 0);
	}

	private function renderResponsibleContact(TCPDF $pdf, array $document, array $user): void
	{
		$name = trim((string)($document['responsible'] ?? ''));

		if ($name === '') {
			return;
		}

		$position = trim((string)($user['position'] ?? ''));
		$phone = trim((string)($user['phone'] ?? ''));
		$mobile = trim((string)($user['mobile'] ?? ''));
		$email = trim((string)($user['email'] ?? ''));

		$pdf->ln(12);

		$pdf->SetFont('freesansb', 'B', 11);
		$pdf->MultiCell(90, 0, $this->translate('DOCUMENTS_RESPONSIBLE_TITLE'), 0, 'L', false, 1, 20);

		$pdf->ln(2);

		$pdf->SetFont('freesansb', 'B', 10);
		$pdf->MultiCell(90, 0, $name, 0, 'L', false, 1, 20);

		if ($position !== '') {
			$pdf->SetFont('freesans', '', 9);
			$pdf->MultiCell(90, 0, $position, 0, 'L', false, 1, 20);
		}

		$pdf->ln(2);
		$pdf->SetFont('freesans', '', 9);

		if ($phone !== '') {
			$pdf->MultiCell(90, 0, $this->translate('DOCUMENTS_PHONE') . ': ' . $phone, 0, 'L', false, 1, 20);
		}

		if ($mobile !== '') {
			$pdf->MultiCell(90, 0, $this->translate('DOCUMENTS_MOBILE') . ': ' . $mobile, 0, 'L', false, 1, 20);
		}

		if ($email !== '') {
			$pdf->MultiCell(90, 0, $this->translate('DOCUMENTS_EMAIL') . ': ' . $email, 0, 'L', false, 1, 20);
		}

		$pdf->ln(2);

		$pdf->SetFont('freesans', '', 9);
		$pdf->MultiCell(90, 0, $this->translate('DOCUMENTS_RESPONSIBLE_TEXT'), 0, 'L', false, 1, 20);
	}

	/* ===========================================================
	 * Small helpers used by the methods above
	 * ===========================================================
	 */

	private function addLogo($x, $y, $width, $website, array $template, TCPDF $pdf)
	{
		if (!empty($template['logo'])) {
			$logoFile = BASE_PATH.'/files/images/'.$template['logo'];
			if (is_file($logoFile)) {
				$pdf->Image($logoFile, $x, $y, $width, 0, '', $website ?: '');
			}
		}
	}

	private function positionsHeader(TCPDF $pdf, array $settings)
	{
		if (!empty($settings['showPrices'])) {
			$pdf->Cell(10, 5, $this->translate('DOCUMENTS_POSITION'), 'LTB');
			$pdf->setCellPaddings(0, 0, 0, 0);
			$pdf->Cell(98, 5, $this->translate('DOCUMENTS_DESCRIPTION'), 'TB');
			$pdf->Cell(10, 5, $this->translate('DOCUMENTS_QUANTITY'), 'TB');
			$pdf->Cell(12, 5, $this->translate('DOCUMENTS_UOM'), 'TB', 0, 'C');
			$pdf->Cell(25, 5, $this->translate('DOCUMENTS_PRICE_SINGLE'), 'TB', 0, 'C');
			$pdf->Cell(25, 5, $this->translate('DOCUMENTS_PRICE_TOTAL'), 'TBR', 0, 'C');
		} else {
			$pdf->Cell(10, 5, $this->translate('DOCUMENTS_POSITION'), 'LTB');
			$pdf->setCellPaddings(0, 0, 0, 0);
			$pdf->Cell(25, 5, $this->translate('DOCUMENTS_SKU'), 'TB', 0, 'C');
			$pdf->Cell(95, 5, $this->translate('DOCUMENTS_DESCRIPTION'), 'TB', 0, 'L');
			$pdf->Cell(25, 5, $this->translate('DOCUMENTS_QUANTITY'), 'TB', 0, 'C');
			$pdf->Cell(25, 5, $this->translate('DOCUMENTS_UOM'), 'TBR', 0, 'C');
		}
		$pdf->ln(5);
	}

	private function getPositionImage($position, array $media, string $mediaPath): ?string
	{
		$itemId = (int)($position->itemid ?? 0);

		if ($itemId <= 0 || empty($media[$itemId])) {
			return null;
		}

		foreach ($media[$itemId] as $image) {
			$url = is_array($image)
				? ($image['url'] ?? '')
				: ($image->url ?? '');

			if ($url === '') {
				continue;
			}

			$file = $mediaPath . $url;

			if (is_file($file)) {
				return $file;
			}
		}

		return null;
	}

	private function drawPositionRow(TCPDF $pdf, $p, string $positionNumber, array $settings, bool $isChild = false, ?string $imageFile = null)
	{
		$x = $pdf->GetX();
		$y = $pdf->GetY();

		$pdf->setCellPaddings(0, 2, 0, 0);

		$indent = $isChild ? 8 : 0;

		$imageWidth = 25;
		$imageHeight = 25;
		$imageGap = 3;
		$hasImage = !$isChild && $imageFile !== null;

		$title = trim((string)($p->title ?? ''));
		$desc = trim((string)($p->description ?? ''));
		$sku = trim((string)($p->sku ?? ''));
		$qty = $p->quantity ?? 1;
		$uom = $p->uom ?? '';
		$price = $p->price ?? 0;
		$total = $p->total ?? 0;

		if (!empty($settings['showPrices'])) {
			$descX = $x + 10 + $indent;
			$descWidth = 98 - $indent;
		} else {
			$descX = $x + 35 + $indent;
			$descWidth = 95 - $indent;
		}

		$textX = $descX;
		$textWidth = $descWidth;

		if ($hasImage) {
			$textX += $imageWidth + $imageGap;
			$textWidth -= $imageWidth + $imageGap;
		}

		$fontSize = $isChild ? 8.5 : 9;
		$titleFontSize = $isChild ? 8.5 : 9;

		$pdf->SetFont('freesans', '', $fontSize);

		if ($hasImage) {
			$pdf->Image($imageFile, $descX, $y + 2, $imageWidth, $imageHeight, '', '', 'N');
		}

		if (!empty($settings['showPrices'])) {
			// Right side fixed columns
			$pdf->MultiCell(10, 0, $positionNumber, 0, 'C', false, 0, $x, $y, true, 0);
			$pdf->MultiCell(10, 0, $qty, 0, 'C', false, 0, $x + 108, $y, true, 0);

			if ($uom) {
				$pdf->MultiCell(12, 0, $uom, 0, 'C', false, 0, $x + 118, $y, true, 0);
			}

			$pdf->MultiCell(25, 0, $price, 0, 'C', false, 0, $x + 130, $y, true, 0);
			$pdf->MultiCell(25, 0, $total, 0, 'C', false, 0, $x + 155, $y, true, 0);

			// Left content column
			$currentY = $y;

			if ($sku !== '') {
				$pdf->SetFont('freesans', '', $fontSize);
				$pdf->MultiCell($textWidth, 0, $sku, 0, 'L', false, 1, $textX, $currentY, true, 0);
				$currentY = $pdf->GetY();
			}

			if ($title !== '') {
				$pdf->SetFont('freesansb', 'B', $titleFontSize);
				$pdf->MultiCell($textWidth, 0, $title, 0, 'L', false, 1, $textX, $currentY, true, 0);
				$currentY = $pdf->GetY();
			}

			if ($desc !== '') {
				$pdf->SetFont('freesans', '', $fontSize);
				$pdf->MultiCell($textWidth, 0, $desc, 0, 'L', false, 1, $textX, $currentY, true, 0);
				$currentY = $pdf->GetY();
			}
		} else {
			// No-price layout
			$pdf->MultiCell(10, 0, $positionNumber, 0, 'C', false, 0, $x, $y, true, 0);
			$pdf->MultiCell(25, 0, $qty, 0, 'C', false, 0, $x + 130, $y, true, 0);

			if ($uom) {
				$pdf->MultiCell(25, 0, $uom, 0, 'C', false, 0, $x + 155, $y, true, 0);
			}

			$currentY = $y;

			if ($sku !== '') {
				$pdf->SetFont('freesans', '', $fontSize);
				$pdf->MultiCell(25 - $indent, 0, $sku, 0, 'C', false, 1, $x + 10 + $indent, $currentY, true, 0);
			}

			if ($title !== '') {
				$pdf->SetFont('freesansb', 'B', $titleFontSize);
				$pdf->MultiCell($textWidth, 0, $title, 0, 'L', false, 1, $textX, $currentY, true, 0);
				$currentY = $pdf->GetY();
			}

			if ($desc !== '') {
				$pdf->SetFont('freesans', '', $fontSize);
				$pdf->MultiCell($textWidth, 0, $desc, 0, 'L', false, 1, $textX, $currentY, true, 0);
				$currentY = $pdf->GetY();
			}


		}

		$rowBottom = $pdf->GetY();

		if ($hasImage) {
			$imageBottom = $y + $imageHeight + 2;

			if ($imageBottom > $rowBottom) {
				$rowBottom = $imageBottom;
			}
		}

		$pdf->SetY($rowBottom);

		return [$descX, $descWidth];
	}

	private function totalBox(TCPDF $pdf, array $document)
	{
		$yStart = $pdf->GetY();

		// expects formatted strings already in $document['subtotal'], ['taxes'], ['total'], ['taxrate']
		$x = 120;
		$y = $pdf->GetY();

		$subtotal = $document['subtotal'] ?? '';
		$taxrate = $document['taxrate'] ?? '';
		$taxes = $document['taxes'] ?? '';
		$total = $document['total'] ?? '';

		$pdf->ln(4);
		$pdf->SetFont('freesansb', 'B', 9);
		$pdf->setCellPaddings(3, 1, 3, 1);
		$pdf->MultiCell(45, 0, $this->translate('DOCUMENTS_SUBTOTAL'), 'LT', 'L', false, 0 ,$x);
		$pdf->MultiCell(30, 0, $subtotal, 'TR', 'R', false, 1);

		$pdf->setCellPaddings(3, 0, 3, 1);
		$taxgroups = $document['taxgroups'] ?? [];
		$formattedRate = !$taxgroups;
		if (!$taxgroups) $taxgroups = [($taxrate ?? '') => $taxes];
		$locale = $this->locale ?? Zend_Registry::get('Zend_Locale');
		foreach ($taxgroups as $rate => $value) {
			$label = $this->translate('DOCUMENTS_TAXES');
			if ($rate !== '') {
				$label .= ' (' . ($formattedRate ? $rate : Zend_Locale_Format::toNumber($rate, ['precision' => 2, 'locale' => $locale])) . '%)';
			}
			$pdf->MultiCell(45, 0, $label, 'L', 'L', false, 0 ,$x);
			$pdf->MultiCell(30, 0, $value, 'R', 'R', false, 1);
		}

		$pdf->setCellPaddings(3, 1, 3, 1);
		$pdf->MultiCell(45, 0, $this->translate('DOCUMENTS_TOTAL'), 'LBT', 'L', false, 0 ,$x);
		$pdf->MultiCell(30, 0, $total, 'RBT', 'R', false, 1);

		// optional prepayment/balance if present
		if (!empty($document['prepayment_raw']) && !empty($document['balance'])) {
			$pdf->MultiCell(45, 0, $this->translate('DOCUMENTS_PREPAYMENT'), 'L', 'L', false, 0 ,$x);
			$pdf->MultiCell(30, 0, '- '.$document['prepayment'], 'R', 'R', false, 1);
			$pdf->MultiCell(45, 0, $this->translate('DOCUMENTS_BALANCE'), 'LB', 'L', false, 0 ,$x);
			$pdf->MultiCell(30, 0, $document['balance'], 'RB', 'R', false, 1);
		}

		$yEnd = $pdf->GetY();

		$pdf->setY($yStart);

		return $yEnd;
	}

	private function addPageInfoLine(TCPDF $pdf, array $document, $controller)
	{
		// Line with documentId/date/customerId at top of page
		$docIdField = $this->getDocumentIdField($controller);
		$documentId = $document[$docIdField] ?? '';
		$docDateField = $this->getDocumentDateField($controller);
		$documentDate = $this->formatDate($document[$docDateField]);

		$pdf->setCellPaddings(1, 1, 0, 0);
		$pdf->SetFont('freesans', '', 8);

		$pdf->Write(0, $this->translate('DOCUMENTS_' . mb_strtoupper($controller) . '_ID').' ');
		$pdf->SetFont('freesansb', 'B', 8);
		$pdf->Write(0, ($documentId ?: ' - - - - - ').'   ');

		$pdf->SetFont('freesans', '', 8);
		$pdf->Write(0, $this->translate('DOCUMENTS_' . mb_strtoupper($controller) . '_DATE').' ');
		$pdf->SetFont('freesansb', 'B', 8);
		$pdf->Write(0, ($documentDate ?: ' - - - - - ').'   ');

		$pdf->SetFont('freesans', '', 8);
		$pdf->Write(0, $this->translate('DOCUMENTS_CUSTOMER_ID').' ');
		$pdf->SetFont('freesansb', 'B', 8);
		$pdf->Write(0, ($document['contactid'] ?? ''));

		$pdf->MultiCell(0, 5, ' ', 'B', 'L', false, 1, '', $pdf->getY(), true, 0);
		$pdf->ln();
	}

	private function isIncludedOption($opt): bool
	{
		$price = null;

		if (is_array($opt)) {
			$price = $opt['price'] ?? null;
		} else {
			$price = $opt->price ?? null;
		}

		if ($price === null) {
			return true;
		}

		if ($price === '') {
			return false;
		}

		return is_numeric($price) && (float)$price === 0.0;
	}

	private function isSkuInList($sku, array $list): bool
	{
		return $sku && array_search($sku, $list, true) !== false;
	}

	private function renderableOptionPrice($val): string
	{
		if ($val === null) {
			return $this->translate('DOCUMENTS_OPTION_INCLUDED');
		}

		if (is_numeric($val)) {
			$f = (float)$val;

			if ($f === 0.0) {
				return $this->translate('DOCUMENTS_OPTION_INCLUDED');
			}

			if ($f === -1.0) {
				return $this->translate('DOCUMENTS_OPTION_ON_REQUEST');
			}

			if ($f === -2.0) {
				return $this->translate('DOCUMENTS_OPTION_UNAVAILABLE');
			}
		}

		return (string)$val;
	}

	private function formatDate($date, $format = 'd.m.Y')
	{
		if (empty($date) || $date === '0000-00-00') {
			return null;
		}
		try {
			return (new DateTime($date))->format($format);
		} catch (Exception $e) {
			return null; // fallback for invalid dates
		}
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
