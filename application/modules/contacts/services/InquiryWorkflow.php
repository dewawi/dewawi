<?php

class Contacts_Service_InquiryWorkflow
{
	private int $contactClientId;
	private int $salesClientId;
	private int $itemClientId;

	public function __construct()
	{
		$client = Zend_Registry::get('Client');
		$defaultClientId = (int)($client['id'] ?? 0);
		$isChild = !empty($client['parentid']);
		$this->contactClientId = $isChild ? (int)($client['modules']['contacts'] ?? 0) : $defaultClientId;
		$this->salesClientId = $isChild ? (int)($client['modules']['sales'] ?? 0) : $defaultClientId;
		$this->itemClientId = $isChild ? (int)($client['modules']['items'] ?? 0) : $defaultClientId;

		if ($this->contactClientId <= 0) {
			throw new RuntimeException('Inquiry workflow client context is missing.');
		}
	}

	public function buildContext(array $inquiry): array
	{
		$defaults = $this->getContactDefaults($inquiry);

		return [
			'contact' => $this->getContact((int)($inquiry['contactid'] ?? 0)),
			'quote' => $this->getQuote((int)($inquiry['quoteid'] ?? 0)),
			'quote_linked' => (int)($inquiry['quoteid'] ?? 0) > 0,
			'suggestions' => $this->findContactSuggestions($defaults),
			'contact_defaults' => $defaults,
			'item' => $this->findItem($inquiry),
		];
	}

	public function getContactDefaults(array $inquiry): array
	{
		$data = $this->data($inquiry);
		$company = $this->first($data, ['firma', 'company', 'name1']);
		$firstname = $this->first($data, ['firstname', 'vorname']);
		$lastname = $this->first($data, ['lastname', 'nachname']);
		$person = $this->first($data, ['ansprechpartner', 'contactperson', 'name']);

		if ($person !== '' && $firstname === '' && $lastname === '') {
			$parts = preg_split('/\s+/', $person, 2);
			$firstname = count($parts) > 1 ? (string)$parts[0] : '';
			$lastname = (string)($parts[count($parts) - 1] ?? '');
		}

		$name1 = $company ?: trim($firstname.' '.$lastname);
		$email = $this->first($data, ['email', 'e-mail', 'mail']);
		if ($name1 === '') $name1 = $email;

		return [
			'name1' => $name1,
			'name2' => $company !== '' ? trim($firstname.' '.$lastname) : '',
			'firstname' => $firstname,
			'lastname' => $lastname,
			'street' => $this->first($data, ['street', 'strasse', 'straße', 'adresse', 'address']),
			'postcode' => $this->first($data, ['postcode', 'plz', 'zip']),
			'city' => $this->first($data, ['city', 'stadt']),
			'country' => $this->first($data, ['country', 'land']) ?: 'DE',
			'phone' => $this->first($data, ['phone', 'telefon', 'telephone']),
			'email' => $email,
			'confirm_duplicate' => 0,
		];
	}

	public function findContactSuggestions(array $data): array
	{
		$contactDb = (new Contacts_Model_DbTable_Contact())->setClientId($this->contactClientId);
		$queries = array_values(array_unique(array_filter([
			trim((string)($data['email'] ?? '')),
			trim((string)($data['name1'] ?? '')),
			trim((string)($data['name2'] ?? '')),
		])));
		$suggestions = [];

		foreach ($queries as $query) {
			if (mb_strlen($query) < 2) continue;

			foreach ($contactDb->suggestContacts($query, $this->contactClientId, 5) as $suggestion) {
				$suggestions[(int)$suggestion['id']] = $suggestion;
			}
		}

		return array_values($suggestions);
	}

	public function assignContact(int $inquiryId, int $contactId): void
	{
		if ($contactId > 0 && !$this->getContact($contactId)) {
			throw new InvalidArgumentException('Invalid contact assignment.');
		}

		$inquiryDb = new Contacts_Model_DbTable_Inquiry();
		$adapter = $inquiryDb->getAdapter();

		try {
			$adapter->beginTransaction();
			if (!$inquiryDb->getByIdForUpdate($inquiryId)) throw new RuntimeException('Inquiry not found.');
			$inquiryDb->updateById($inquiryId, ['contactid' => $contactId ?: null]);
			$adapter->commit();
		} catch (Exception $e) {
			$adapter->rollBack();
			throw $e;
		}
	}

	public function createContact(int $inquiryId, array $data): int
	{
		$inquiryDb = new Contacts_Model_DbTable_Inquiry();
		$adapter = $inquiryDb->getAdapter();
		$contactDb = (new Contacts_Model_DbTable_Contact())->setClientId($this->contactClientId);
		$incrementDb = (new Application_Model_DbTable_Increment())->setClientId($this->contactClientId);

		try {
			$adapter->beginTransaction();
			$inquiry = $inquiryDb->getByIdForUpdate($inquiryId);
			if (!$inquiry) throw new RuntimeException('Inquiry not found.');
			if (!empty($inquiry['contactid'])) throw new RuntimeException('Inquiry already has a contact.');

			$contactNumber = (int)$incrementDb->getIncrement('contactid', true);
			while ($contactDb->fetchRow($contactDb->select()
				->where('contactid = ?', $contactNumber)
				->where('clientid = ?', $this->contactClientId)
				->where('deleted = ?', 0)
			)) $contactNumber++;

			$contactId = $contactDb->create([
				'contactid' => $contactNumber,
				'catid' => 0,
				'name1' => trim((string)$data['name1']),
				'name2' => trim((string)($data['name2'] ?? '')),
			]);
			$incrementDb->setIncrement($contactNumber, 'contactid');

			$roleDb = (new Contacts_Model_DbTable_Contactrole())->setClientId($this->contactClientId);
			$roleDb->syncForContact($contactId, ['prospect']);

			if ($this->hasAny($data, ['street', 'postcode', 'city'])) {
				$addressDb = (new Contacts_Model_DbTable_Address())->setClientId($this->contactClientId);
				$addressDb->createForParent($contactId, 'contacts', 'contact', [
					'type' => 'billing',
					'street' => trim((string)($data['street'] ?? '')),
					'postcode' => trim((string)($data['postcode'] ?? '')),
					'city' => trim((string)($data['city'] ?? '')),
					'country' => trim((string)($data['country'] ?? '')),
				]);
			}

			if (trim((string)($data['phone'] ?? '')) !== '') {
				$phoneDb = (new Contacts_Model_DbTable_Phone())->setClientId($this->contactClientId);
				$phoneDb->createForParent($contactId, 'contacts', 'contact', [
					'type' => 'phone',
					'phone' => trim((string)$data['phone']),
				]);
			}

			$emailParentId = $contactId;
			$emailController = 'contact';
			if ($this->hasAny($data, ['firstname', 'lastname'])) {
				$personDb = (new Contacts_Model_DbTable_Contactperson())->setClientId($this->contactClientId);
				$emailParentId = $personDb->createForParent($contactId, 'contacts', 'contact', [
					'firstname' => trim((string)($data['firstname'] ?? '')),
					'lastname' => trim((string)($data['lastname'] ?? '')) ?: trim((string)$data['name1']),
				]);
				$emailController = 'contactperson';
			}

			if (trim((string)($data['email'] ?? '')) !== '') {
				$emailDb = (new Contacts_Model_DbTable_Email())->setClientId($this->contactClientId);
				$emailDb->createForParent($emailParentId, 'contacts', $emailController, [
					'email' => trim((string)$data['email']),
					'password' => password_hash(bin2hex(random_bytes(10)), PASSWORD_DEFAULT),
				]);
			}

			$inquiryDb->updateById($inquiryId, ['contactid' => $contactId]);
			$adapter->commit();
			return $contactId;
		} catch (Exception $e) {
			$adapter->rollBack();
			throw $e;
		}
	}

	public function createQuoteDraft(int $inquiryId): array
	{
		if ($this->salesClientId <= 0) throw new RuntimeException('Sales client context is missing.');

		$inquiryDb = new Contacts_Model_DbTable_Inquiry();
		$adapter = $inquiryDb->getAdapter();

		try {
			$adapter->beginTransaction();
			$inquiry = $inquiryDb->getByIdForUpdate($inquiryId);
			if (!$inquiry) throw new RuntimeException('Inquiry not found.');

			if (!empty($inquiry['quoteid'])) {
				$quote = $this->getQuote((int)$inquiry['quoteid']);
				if (!$quote) throw new RuntimeException('Linked quote is not available.');
				$adapter->commit();
				return ['id' => (int)$quote['id'], 'created' => false];
			}

			$contactId = (int)($inquiry['contactid'] ?? 0);
			if (!$this->getContact($contactId)) throw new RuntimeException('A customer must be assigned first.');

			$data = $this->data($inquiry);
			$summary = $this->summary($inquiry);
			$machine = $summary['machine'] ?? null;
			$item = $this->findItem($inquiry, $summary);
			$warnings = [];
			$quoteData = (new Sales_Service_CreateDataFactory())->build('quote', $contactId);
			$quoteData['subject'] = $this->first($data, ['subject', 'betreff']) ?: (string)($summary['subject'] ?? '') ?: $this->first($data, ['titel']);
			$quoteData['reference'] = $this->first($data, ['projektname', 'project', 'reference']);
			$quoteData['info'] = $this->first($data, ['message', 'nachricht']);
			$quoteData['subtotal'] = 0;
			$quoteData['taxes'] = 0;
			$quoteData['total'] = 0;
			// Internal notes keep the inquiry and the revision-bound sizing basis next to the draft.
			$notes = [$this->translate('MESSAGES_INQUIRY_QUOTE_SOURCE', [(int)$inquiry['id']])];
			foreach ($summary['sections'] ?? [] as $section) if (in_array($section['key'], ['equipment', 'technical'], true)) foreach ($section['rows'] as $row) $notes[] = $row['label'].': '.$row['value'];
			if ($machine && !$item) { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_ITEM_CHANGED', [$machine['sku']]); $warnings[] = 'item_unavailable'; }

			$quoteDb = (new Sales_Model_DbTable_Quote())->setClientId($this->salesClientId);
			$quoteId = $quoteDb->create($quoteData);

			if ($item) {
				$quantity = (float)$this->first($data, ['quantity', 'menge', 'qty']);
				if ($quantity <= 0) $quantity = 1;
				// Same base price and currency as a regular item position; a missing price is flagged and blocks finalization.
				$price = (float)($item['price'] ?? 0);
				$currency = (string)($item['currency'] ?: $quoteData['currency']);
				// A public selection documents the net price the customer was shown (special price if valid). It is the starting point
				// without further price rules; a later change of the article prices is noted for review, never applied silently.
				$documented = $machine['evidence']['commercial']['public_price'] ?? null;
				if ($machine && is_array($documented) && is_numeric($documented['price'] ?? null) && (float)$documented['price'] > 0) {
					$price = (float)$documented['price'];
					$currency = (string)$documented['currency'];
					$formatter = new Shops_Service_InquirySummary($this->locale());
					$notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_PUBLIC_PRICE', [$formatter->price($documented)]);
					$current = Shops_Service_InquirySelection::publicPrice($item, $this->currencyActive((string)$item['currency']));
					if ($current !== array_intersect_key($documented, $current ?? $documented)) { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_PRICE_CHANGED', [$formatter->price($current)]); $warnings[] = 'price_changed'; }
				}
				if ($price <= 0) { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_PRICE_MISSING', [(string)$item['sku']]); $warnings[] = 'price_missing'; }
				$taxrate = (float)$adapter->fetchOne($adapter->select()
					->from('taxrate', ['rate'])
					->where('id = ?', (int)($item['taxid'] ?? 0))
					->where('clientid = ?', $this->itemClientId)
					->where('deleted = ?', 0)
					->limit(1));
				$uom = (string)$adapter->fetchOne($adapter->select()
					->from('uom', ['title'])
					->where('id = ?', (int)($item['uomid'] ?? 0))
					->where('clientid = ?', $this->itemClientId)
					->where('deleted = ?', 0)
					->limit(1));
				$positionDb = (new Sales_Model_DbTable_Quotepos())->setClientId($this->salesClientId);
				$machinePosition = $positionDb->addPosition([
					'parentid' => $quoteId,
					'itemid' => (int)$item['id'],
					'possetid' => 0,
					'sku' => (string)$item['sku'],
					'title' => (string)$item['title'],
					'description' => (string)($item['description'] ?? '').($machine ? $this->technicalDescription($summary, $machine) : ''),
					'price' => $price,
					'taxrate' => $taxrate,
					'quantity' => $quantity,
					'total' => $price * $quantity,
					'currency' => $currency,
					'uom' => $uom,
				]);
				if (is_array($machine['equipment'] ?? null)) $this->addEquipment($positionDb, $quoteId, $machinePosition, (int)$item['id'], $machine['equipment'], $taxrate, $currency, $notes, $warnings);
				Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($quoteId, 'sales', 'quote');
			}

			$quoteDb->updateById($quoteId, ['notes' => implode("\n", $notes)]);
			$inquiryDb->updateById($inquiryId, ['quoteid' => $quoteId]);
			$adapter->commit();
			return ['id' => $quoteId, 'created' => true] + ($warnings ? ['warnings' => $warnings] : []);
		} catch (Exception $e) {
			$adapter->rollBack();
			throw $e;
		}
	}

	// Chosen equipment of a public selection as sub-positions of the machine, like the regular option takeover: paid options at
	// the documented price, options on request at 0 (finalization then requires a price). Standard equipment and package
	// components are not charged again; changed, missing and unavailable options are noted for review, never applied silently.
	private function addEquipment(Sales_Model_DbTable_Quotepos $positionDb, int $quoteId, int $masterId, int $itemId, array $equipment, float $taxrate, string $currency, array &$notes, array &$warnings): void
	{
		$sets = $current = [];
		foreach ((new Items_Model_DbTable_Itemoptset())->setClientId($this->itemClientId)->getPositionSets($itemId) as $set) $sets[(int)$set->id] = trim((string)$set->title);
		foreach ((new Items_Model_DbTable_Itemopt())->setClientId($this->itemClientId)->getPositions($itemId) as $option) {
			if (!isset($sets[(int)$option->optsetid])) continue;
			$code = trim((string)$option->sku);
			$current[Shops_Service_SelectionEquipment::key($sets[(int)$option->optsetid], $code !== '' ? 'code:'.$code : 'title:'.trim((string)$option->title))] = $option;
		}
		$formatter = new Shops_Service_InquirySummary($this->locale());
		$money = fn(?float $amount): string => $amount === null ? $this->translate('INQUIRY_SUMMARY_PRICE_ON_REQUEST') : $formatter->price(['price' => $amount, 'currency' => $currency]);
		$open = $contents = $replaced = [];
		// Package contents are not positions of their own; the package position names them and what they replace.
		foreach ($equipment['selected'] as $entry) if ($entry['status'] === 'package') {
			$contents[$entry['package']][] = $entry['title'];
			$replaced[$entry['package']] = array_merge($replaced[$entry['package']] ?? [], $entry['replaces'] ?? []);
		}
		foreach ($equipment['selected'] as $entry) {
			if ($entry['status'] === 'package') continue;
			$option = $current[$entry['key']] ?? null;
			if (!$option || Items_Model_DbTable_Itemopt::priceState($option->price) === 'unavailable') {
				$notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_UNAVAILABLE', [$entry['title']]); $warnings[] = 'equipment_unavailable';
				continue;
			}
			$maintained = is_numeric($option->price) && (float)$option->price > 0 ? (float)$option->price : null;
			$documented = $entry['status'] === 'priced' && $entry['price'] !== null ? (float)$entry['price'] : null;
			// Without a shown price (or on request) the maintained price is the start, as in the regular option takeover.
			$price = $documented ?? $maintained ?? 0.0;
			if ($documented !== null && $documented !== $maintained) { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_PRICE_CHANGED', [$entry['title'], $money($documented), $money($maintained)]); $warnings[] = 'price_changed'; }
			if ($entry['status'] === 'on_request' || $price <= 0) $open[] = $entry['title'];
			$quantity = (float)$entry['quantity'] > 0 ? (float)$entry['quantity'] : 1.0;
			$replaces = array_values(array_unique(array_merge($entry['replaces'] ?? [], $replaced[$entry['key']] ?? [])));
			$description = implode("\n", array_filter([trim((string)$option->description),
				empty($contents[$entry['key']]) ? '' : $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_CONTENTS', [implode(', ', $contents[$entry['key']])]),
				$replaces ? $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_REPLACES', [implode(', ', $replaces)]) : ''], 'strlen'));
			$positionDb->addPosition([
				'parentid' => $quoteId,
				'masterid' => $masterId,
				'possetid' => 0,
				'itemid' => (int)$option->itemid ?: $itemId,
				'sku' => (string)$option->sku,
				'title' => (string)$option->title,
				'description' => $description,
				'price' => $price,
				'taxrate' => $taxrate,
				'quantity' => $quantity,
				'total' => $price * $quantity,
				'currency' => $currency,
				'uom' => (string)$option->uom,
			]);
		}
		if ($open) { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_ON_REQUEST', [implode(', ', $open)]); $warnings[] = 'equipment_review'; }
		if ($equipment['supplier']) $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_SUPPLIER', [implode(', ', array_column($equipment['supplier'], 'group'))]);
		if ($equipment['reviews']) $warnings[] = 'equipment_review';
		$warnings = array_values(array_unique($warnings));
	}

	// Option states maintained for an item; an empty result means the item has no option mapping yet.
	public function optionSummary(int $itemId): array
	{
		$summary = ['included' => 0, 'priced' => 0, 'on_request' => 0, 'unavailable' => 0];
		$options = (new Items_Model_DbTable_Itemopt())->setClientId($this->itemClientId);
		foreach ($options->getPositions($itemId) as $option) $summary[Items_Model_DbTable_Itemopt::priceState($option->price)]++;
		return $summary;
	}

	public function getContact(int $id): ?array
	{
		if ($id <= 0) return null;
		return (new Contacts_Model_DbTable_Contact())->setClientId($this->contactClientId)->getById($id);
	}

	private function getQuote(int $id): ?array
	{
		if ($id <= 0 || $this->salesClientId <= 0) return null;
		return (new Sales_Model_DbTable_Quote())->setClientId($this->salesClientId)->getById($id);
	}

	// Readable, verified selection of an inquiry; the form definition provides labels and options.
	private function summary(array $inquiry): ?array
	{
		$data = $this->data($inquiry);
		if (!is_array($data['_selection'] ?? null)) return null;
		$fields = $inquiry['form_fields'] ?? (new Contacts_Model_DbTable_Inquiry())->getDetail((int)$inquiry['id'])['form_fields'] ?? '';
		$config = json_decode((string)$fields, true);
		return (new Shops_Service_InquirySummary($this->locale()))->build(is_array($config) ? $config : [], $data, $inquiry, true);
	}

	private function technicalDescription(array $summary, array $machine): string
	{
		$lines = [];
		foreach ($summary['sections'] as $section) {
			if (!in_array($section['key'], ['requirements', 'selected'], true)) continue;
			foreach ($section['rows'] as $row) if (($row['key'] ?? '') !== 'price' && !in_array($row['value'], [$machine['sku'], $machine['title']], true)) $lines[] = htmlspecialchars($row['label'].': '.$row['value'], ENT_QUOTES, 'UTF-8');
		}
		return '<p><strong>'.htmlspecialchars($this->translate('MESSAGES_INQUIRY_QUOTE_TECHNICAL'), ENT_QUOTES, 'UTF-8').'</strong><br>'.implode('<br>', $lines).'</p>';
	}

	private function locale(): string
	{
		$translator = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
		return $translator instanceof DEEC_Translate ? $translator->getLocale() : 'de_DE';
	}

	private function currencyActive(string $code): bool
	{
		if ($code === '' || $this->itemClientId <= 0) return false;
		$adapter = Zend_Db_Table::getDefaultAdapter();
		return (bool)$adapter->fetchOne($adapter->select()->from('currency', ['id'])->where('clientid = ?', $this->itemClientId)->where('code = ?', $code)->where('deleted = ?', 0)->limit(1));
	}

	private function translate(string $key, array $args = []): string
	{
		$translator = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
		return $translator instanceof DEEC_Translate ? $translator->t($key, $args) : vsprintf($key, $args);
	}

	private function findItem(array $inquiry, ?array $summary = null): ?array
	{
		if ($this->itemClientId <= 0) return null;
		$itemDb = (new Items_Model_DbTable_Item())->setClientId($this->itemClientId);
		// A verified selection names the article by ID; its SKU must still match the stored evidence.
		$machine = ($summary ?? $this->summary($inquiry))['machine'] ?? null;
		$data = $this->data($inquiry);
		if ($machine) {
			$item = $machine['itemid'] > 0 ? $itemDb->getById($machine['itemid']) : null;
			return $item && (string)$item['sku'] === $machine['sku'] ? $item : null;
		}
		// Unverifiable selection evidence never falls back to the SKU it overwrote.
		if (isset($data['_selection']['bergcold']) || isset($data['_selection']['bergcold_public'])) return null;
		$sku = $this->first($data, ['sku', 'item_sku', 'artikelnummer']);
		if ($sku === '') return null;

		$item = $itemDb->getItemBySKU($sku);
		if (!$item) return null;

		$count = (int)$itemDb->getAdapter()->fetchOne($itemDb->getAdapter()->select()
			->from('item', ['COUNT(*)'])
			->where('sku = ?', $sku)
			->where('clientid = ?', $this->itemClientId)
			->where('deleted = ?', 0));

		return $count === 1 ? $item : null;
	}

	// View rows carry decoded data, database rows the stored JSON.
	private function data(array $inquiry): array
	{
		$data = is_array($inquiry['data'] ?? null) ? $inquiry['data'] : json_decode((string)($inquiry['data'] ?? ''), true);
		return is_array($data) ? $data : [];
	}

	private function first(array $data, array $keys): string
	{
		foreach ($keys as $key) {
			$value = $data[$key] ?? null;
			if (is_scalar($value) && trim((string)$value) !== '') return trim((string)$value);
		}
		return '';
	}

	private function hasAny(array $data, array $keys): bool
	{
		foreach ($keys as $key) {
			if (trim((string)($data[$key] ?? '')) !== '') return true;
		}
		return false;
	}
}
