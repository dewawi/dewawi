<?php

class DEEC_Document_FinalizeValidator
{
	protected const DOCUMENTS = [
		'sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'],
		'purchases' => ['quoterequest', 'purchaseorder'],
	];

	protected const DELIVERY_DATE_DOCUMENTS = ['quote', 'salesorder', 'deliveryorder', 'quoterequest', 'purchaseorder'];

	protected array $document = [];

	public function validate(array $document, string $module, string $controller): array
	{
		if (!in_array($controller, self::DOCUMENTS[$module] ?? [], true)) return $this->result([], []);

		$errors = [];
		$warnings = [];
		$contactKey = $module === 'purchases'
			? 'DOCUMENT_VALIDATION_SUPPLIER_REQUIRED'
			: 'DOCUMENT_VALIDATION_CUSTOMER_REQUIRED';

		if (empty($document['contactid'])) {
			$errors[] = $this->issue($contactKey, 'customer', 'contactid');
		} elseif (!$this->isValidContact((int)$document['contactid'])) {
			$invalidContactKey = $module === 'purchases'
				? 'DOCUMENT_VALIDATION_SUPPLIER_INVALID'
				: 'DOCUMENT_VALIDATION_CUSTOMER_INVALID';
			$errors[] = $this->issue($invalidContactKey, 'customer', 'contactid');
		}

		$documentFormClass = ucfirst($module) . '_Form_' . ucfirst($controller);
		$documentForm = class_exists($documentFormClass) ? new $documentFormClass() : null;
		$currencyInvalid = trim((string)($document['currency'] ?? '')) === '';
		if ($documentForm) {
			$documentForm->isValidPartial(['currency' => $document['currency'] ?? null]);
			$currencyInvalid = !empty($documentForm->getErrors()['currency']);
		}
		if ($currencyInvalid) {
			$errors[] = $this->issue('DOCUMENT_VALIDATION_CURRENCY_REQUIRED', 'overview', 'currency');
		}

		if (trim((string)($document['language'] ?? '')) === '') {
			$errors[] = $this->issue('DOCUMENT_VALIDATION_LANGUAGE_REQUIRED', 'finish', 'language');
		}

		$positionValidation = $this->validatePositions($document, $module, $controller);
		$errors = array_merge($errors, $positionValidation['errors']);
		$warnings = array_merge($warnings, $positionValidation['warnings']);

		if ($controller === 'invoice' && empty($document['deliverydate'])) {
			$warnings[] = $this->issue('DOCUMENT_VALIDATION_INVOICE_SERVICE_DATE_MISSING', 'overview', 'deliverydate');
		} elseif (in_array($controller, self::DELIVERY_DATE_DOCUMENTS, true) && empty($document['deliverydate'])) {
			$warnings[] = $this->issue('DOCUMENT_VALIDATION_DELIVERY_DATE_MISSING', 'overview', 'deliverydate');
		}

		if ($controller === 'reminder' && empty($document['invoiceid'])) {
			$warnings[] = $this->issue('DOCUMENT_VALIDATION_INVOICE_REFERENCE_MISSING', 'overview', 'invoiceid');
		}

		return $this->result($errors, $warnings);
	}

	protected function isValidContact(int $contactId): bool
	{
		$clientId = $this->moduleClientId('contacts');
		if ($contactId <= 0 || $clientId <= 0) return false;
		$db = (new Contacts_Model_DbTable_Contact())->setClientId($clientId);
		return (bool)$db->getContactWithID($contactId);
	}

	// The item itself lacks a base price, or the position is an item option offered only on request.
	protected function isUnpricedItem(int $itemId, string $sku): bool
	{
		$clientId = $this->moduleClientId('items');
		if ($clientId <= 0) return false;
		$items = new Zend_Db_Table('item');
		$item = $items->fetchRow($items->select()->where('id = ?', $itemId)->where('clientid = ?', $clientId)->where('deleted = ?', 0));
		if (!$item) return false;
		if ((string)$item['sku'] === $sku) return (float)$item['price'] <= 0;
		if ($sku === '') return false;
		$options = new Zend_Db_Table('itemopt');
		$option = $options->fetchRow($options->select()->where('parentid = ?', $itemId)->where('sku = ?', $sku)->where('clientid = ?', $clientId)->where('deleted = ?', 0));
		// Missing or invalid option prices are not "included" for a position: only an explicit price may be offered at 0.
		return $option && (Items_Model_DbTable_Itemopt::priceState($option['price']) === 'on_request' || $option['price'] === null || $option['price'] === '' || (float)$option['price'] < 0);
	}

	// The item of the position itself has no purchase price; options have none of their own.
	protected function isUncostedItem(int $itemId, string $sku): bool
	{
		$clientId = $this->moduleClientId('items');
		if ($clientId <= 0) return false;
		$items = new Zend_Db_Table('item');
		$item = $items->fetchRow($items->select()->where('id = ?', $itemId)->where('clientid = ?', $clientId)->where('deleted = ?', 0));
		return $item && (string)$item['sku'] === $sku && $item['cost'] === null;
	}

	// Quotes prepared from a product sizing must never offer the sized item for free by accident.
	protected function isInquiryQuote(int $quoteId): bool
	{
		$clientId = $this->moduleClientId('shops');
		if ($clientId <= 0 || $quoteId <= 0) return false;
		$inquiries = new Zend_Db_Table('shopinquirydata');
		return (bool)$inquiries->fetchRow($inquiries->select()->where('quoteid = ?', $quoteId)->where('clientid = ?', $clientId)->where('deleted = ?', 0));
	}

	protected function moduleClientId(string $module): int
	{
		if (!Zend_Registry::isRegistered('Client')) return 0;
		$client = (array)Zend_Registry::get('Client');
		return !empty($client['parentid']) ? (int)($client['modules'][$module] ?? 0) : (int)($client['id'] ?? 0);
	}

	public function assertValid(array $document, string $module, string $controller): array
	{
		$validation = $this->validate($document, $module, $controller);
		if (!$validation['canFinalize']) throw new DEEC_Document_ValidationException($validation);
		return $validation;
	}

	protected function validatePositions(array $document, string $module, string $controller): array
	{
		$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller) . 'pos';
		if (!class_exists($class)) return $this->positionResult([$this->issue('DOCUMENT_VALIDATION_POSITIONS_UNAVAILABLE', 'positions')], []);

		$positions = (new $class())->getPositions((int)$document['id']);
		if (count($positions) === 0) return $this->positionResult([$this->issue('DOCUMENT_VALIDATION_POSITION_REQUIRED', 'positions')], []);
		$sizedQuote = null;

		$errors = [];
		$warnings = [];
		$number = 0;
		$relevant = 0;
		$hasZeroPrice = false;
		$hasZeroQuantity = false;
		$this->document = $document;
		$configured = $this->configurationIssues($positions, $module, $controller);
		$formClass = ucfirst($module) . '_Form_' . ucfirst($controller) . 'pos';
		$form = class_exists($formClass) ? new $formClass() : null;
		foreach ($positions as $position) {
			$number++;
			$row = method_exists($position, 'toArray') ? $position->toArray() : (array)$position;
			if (!$this->isRelevantPosition($row)) continue;
			$relevant++;
			if ($this->isTextOnlyPosition($row)) continue;
			$positionId = (int)($row['id'] ?? 0);
			foreach ($configured['errors'][$positionId] ?? [] as [$message, $args]) $errors[] = $this->positionIssue($message, $number, $positionId, 'sku', $args);
			foreach ($configured['warnings'][$positionId] ?? [] as [$message, $args]) $warnings[] = $this->positionIssue($message, $number, $positionId, 'sku', $args);
			$requiredErrors = [];
			if ($form) {
				$form->isValid($row);
				$requiredErrors = $form->getErrors();
			}

			if (!empty($requiredErrors['price']) || !isset($row['price']) || !is_numeric($row['price'])) {
				$errors[] = $this->positionIssue('DOCUMENT_VALIDATION_POSITION_PRICE_INVALID', $number, $positionId, 'price');
			} elseif ((float)$row['price'] == 0.0) {
				// An item or option without a maintained price is reported per position instead of passing as a free position;
				// a chosen option of a configured main position needs its selling price in every quote.
				if (isset($configured['open'][$positionId])) {
					$errors[] = $this->positionIssue('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED', $number, $positionId, 'price');
				} elseif ($module === 'sales' && (int)($row['itemid'] ?? 0) > 0 && $this->isUnpricedItem((int)$row['itemid'], (string)($row['sku'] ?? ''))) {
					$sizedQuote ??= $controller === 'quote' && $this->isInquiryQuote((int)$document['id']);
					if ($sizedQuote) $errors[] = $this->positionIssue('DOCUMENT_VALIDATION_POSITION_PRICE_REQUIRED', $number, $positionId, 'price');
					else $warnings[] = $this->positionIssue('DOCUMENT_VALIDATION_POSITION_PRICE_MISSING', $number, $positionId, 'price');
				} elseif ($module === 'purchases' && (int)($row['itemid'] ?? 0) > 0 && $this->isUncostedItem((int)$row['itemid'], (string)($row['sku'] ?? ''))) {
					// A binding order must not go out at 0 because the item has no purchase price; a purchase price of 0 at the item
					// or a price deliberately set to 0 at a position of an item with a purchase price stays a free position.
					$errors[] = $this->positionIssue('DOCUMENT_VALIDATION_POSITION_PURCHASE_PRICE_REQUIRED', $number, $positionId, 'price');
				} else {
					$hasZeroPrice = true;
				}
			}
			if (!empty($requiredErrors['taxrate']) || !isset($row['taxrate']) || !is_numeric($row['taxrate'])) {
				$errors[] = $this->positionIssue('DOCUMENT_VALIDATION_POSITION_TAXRATE_INVALID', $number, $positionId, 'taxrate');
			}
			if (!empty($requiredErrors['quantity']) || !isset($row['quantity']) || !is_numeric($row['quantity'])) {
				$errors[] = $this->positionIssue('DOCUMENT_VALIDATION_POSITION_QUANTITY_INVALID', $number, $positionId, 'quantity');
			} elseif ((float)$row['quantity'] == 0.0) {
				$hasZeroQuantity = true;
			}
		}

		if ($relevant === 0) $errors[] = $this->issue('DOCUMENT_VALIDATION_POSITION_CONTENT_REQUIRED', 'positions');
		if ($hasZeroQuantity) $warnings[] = $this->issue('DOCUMENT_VALIDATION_ZERO_QUANTITY', 'positions');
		if ($hasZeroPrice) $warnings[] = $this->issue('DOCUMENT_VALIDATION_ZERO_PRICE', 'positions');
		return $this->positionResult($errors, $warnings);
	}

	// Option rules of configured main positions (Sales_Service_PositionConfiguration): unresolved conflicts, unmet requirements
	// and options that are no longer available block the finalization at the affected sub-position; open option prices are
	// returned to be reported with the price check.
	protected function configurationIssues($positions, string $module, string $controller): array
	{
		$result = ['errors' => [], 'warnings' => [], 'open' => []];
		if ($module !== 'sales' || !in_array($controller, Sales_Service_PositionConfiguration::DOCUMENTS, true)) return $result;
		$translate = static fn(string $key, array $args = []): string => Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate')->t($key, $args) : $key;
		$configuration = new Sales_Service_PositionConfiguration($this->moduleClientId('items'));
		$states = $configuration->evaluate($positions);
		foreach ($states as $masterId => $state) {
			$name = static fn(string $code): string => trim((string)($state['options'][$code]['title'] ?? '')) !== '' ? trim((string)$state['options'][$code]['title']).' ('.$code.')' : $code;
			foreach ($state['conflicts'] as $positionId => $conflict) $result['errors'][$positionId][] = ['DOCUMENT_VALIDATION_POSITION_CONFIGURATION', [Sales_Service_PositionConfiguration::describe($conflict + ['state' => $state], $translate)]];
			foreach ($state['missing'] as $missing) $result['errors'][$missing['key']][] = ['DOCUMENT_VALIDATION_POSITION_CONFIGURATION', [$translate('POSITIONS_CONFIGURATION_REQUIRES', [$name($missing['code']), implode($translate('POSITIONS_CONFIGURATION_OR'), array_map($name, $missing['requires']))])]];
			foreach ($state['unknown'] as $positionId => $code) $result['errors'][$positionId][] = ['DOCUMENT_VALIDATION_POSITION_CONFIGURATION', [$translate('POSITIONS_CONFIGURATION_UNKNOWN', [$code])]];
			foreach ($state['ambiguous'] as $positionId => $code) $result['errors'][$positionId][] = ['DOCUMENT_VALIDATION_POSITION_CONFIGURATION', [$translate('POSITIONS_CONFIGURATION_AMBIGUOUS', [$code])]];
			$result['open'] += $state['open'];
		}
		// A quote prepared from an inquiry also keeps its required equipment choices open until the main position of the
		// inquired machine has a chosen option in the named groups; identical copies do not answer or inherit them.
		$hasMain = false;
		foreach ($positions as $position) {
			$row = method_exists($position, 'toArray') ? $position->toArray() : (array)$position;
			$hasMain = $hasMain || (empty($row['masterid']) && (int)($row['itemid'] ?? 0) > 0);
		}
		$equipment = $controller === 'quote' && $hasMain ? $this->inquiryEquipment((int)($this->document['id'] ?? 0)) : null;
		$master = $equipment !== null ? Sales_Service_PositionConfiguration::inquiryMaster($positions, $equipment) : null;
		if ($master !== null) {
			$open = Sales_Service_PositionConfiguration::openInquiryChoices($states[$master] ?? null, $equipment);
			foreach ($open['required'] as $groups) $result['errors'][$master][] = ['DOCUMENT_VALIDATION_POSITION_CONFIGURATION', [$translate('POSITIONS_CONFIGURATION_CHOICE_REQUIRED', [implode(', ', $groups)])]];
			foreach ($open['supplier'] as $group) $result['warnings'][$master][] = ['DOCUMENT_VALIDATION_POSITION_CONFIGURATION', [$translate('POSITIONS_CONFIGURATION_CHOICE_SUPPLIER', [$group])]];
		}
		return $result;
	}

	// Documented equipment choice of the inquiry a quote was prepared from, or null.
	public function inquiryEquipment(int $quoteId): ?array
	{
		$clientId = $this->moduleClientId('shops');
		if ($clientId <= 0 || $quoteId <= 0) return null;
		$inquiries = new Zend_Db_Table('shopinquirydata');
		$row = $inquiries->fetchRow($inquiries->select()->where('quoteid = ?', $quoteId)->where('clientid = ?', $clientId)->where('deleted = ?', 0));
		$data = $row ? json_decode((string)$row['data'], true) : null;
		$record = is_array($data) ? ($data['_selection']['bergcold'] ?? $data['_selection']['bergcold_public'] ?? null) : null;
		return is_array($record['equipment'] ?? null) && is_array($record['equipment']['machine'] ?? null) ? $record['equipment'] : null;
	}

	protected function isRelevantPosition(array $position): bool
	{
		if (!empty($position['itemid'])) return true;
		foreach (['sku', 'title', 'description'] as $field) {
			$value = html_entity_decode(strip_tags((string)($position[$field] ?? '')), ENT_QUOTES, 'UTF-8');
			if (trim(str_replace("\xc2\xa0", ' ', $value)) !== '') return true;
		}
		return false;
	}

	protected function isTextOnlyPosition(array $position): bool
	{
		if ((int)($position['itemid'] ?? 0) > 0 || trim((string)($position['sku'] ?? '')) !== '') return false;
		foreach (['price', 'taxrate', 'quantity'] as $field) {
			if (isset($position[$field]) && $position[$field] !== '') return false;
		}
		return true;
	}

	protected function positionResult(array $errors, array $warnings): array
	{
		return ['errors' => $errors, 'warnings' => $warnings];
	}

	protected function issue(string $message, string $tab, ?string $field = null, array $args = []): array
	{
		return [
			'message' => $message,
			'args' => $args,
			'tab' => $tab,
			'field' => $field,
			'positionId' => null,
		];
	}

	protected function positionIssue(string $message, int $number, int $positionId, string $field, array $args = []): array
	{
		$issue = $this->issue($message, 'positions', $field, array_merge([$number], $args));
		$issue['positionId'] = $positionId;
		return $issue;
	}

	protected function result(array $errors, array $warnings): array
	{
		$status = $errors ? 'error' : ($warnings ? 'warning' : 'success');
		return [
			'status' => $status,
			'canFinalize' => !$errors,
			'errors' => $errors,
			'warnings' => $warnings,
		];
	}
}
