<?php

class Contacts_Service_InquiryWorkflow
{
	// Field names of the contact details in inquiry forms, by role (first filled one wins).
	public const CONTACT_FIELDS = ['company' => ['firma', 'company', 'name1'], 'firstname' => ['firstname', 'vorname'], 'lastname' => ['lastname', 'nachname'], 'person' => ['ansprechpartner', 'contactperson', 'name'],
		'email' => ['email', 'e-mail', 'mail'], 'phone' => ['phone', 'telefon', 'telephone'], 'street' => ['street', 'strasse', 'straße', 'adresse', 'address'], 'postcode' => ['postcode', 'plz', 'zip'], 'city' => ['city', 'stadt'], 'country' => ['country', 'land']];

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
		$role = fn(string $role): string => $this->first($data, self::CONTACT_FIELDS[$role]);
		$company = $role('company');
		$firstname = $role('firstname');
		$lastname = $role('lastname');
		$person = $role('person');

		if ($person !== '' && $firstname === '' && $lastname === '') {
			$parts = preg_split('/\s+/', $person, 2);
			$firstname = count($parts) > 1 ? (string)$parts[0] : '';
			$lastname = (string)($parts[count($parts) - 1] ?? '');
		}

		$name1 = $company ?: trim($firstname.' '.$lastname);
		$email = $role('email');
		if ($name1 === '') $name1 = $email;

		return [
			'name1' => $name1,
			'name2' => $company !== '' ? trim($firstname.' '.$lastname) : '',
			'firstname' => $firstname,
			'lastname' => $lastname,
			'street' => $role('street'),
			'postcode' => $role('postcode'),
			'city' => $role('city'),
			'country' => $role('country') ?: 'DE',
			'phone' => $role('phone'),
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
		$capture = new Contacts_Service_ContactCapture($this->contactClientId);

		try {
			$adapter->beginTransaction();
			$inquiry = $inquiryDb->getByIdForUpdate($inquiryId);
			if (!$inquiry) throw new RuntimeException('Inquiry not found.');
			if (!empty($inquiry['contactid'])) throw new RuntimeException('Inquiry already has a contact.');

			$contactId = $capture->contact($data, ['prospect']);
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
			// Follow-up points of the chosen equipment (what sales checks, open questions, answers) are part of them.
			foreach ($summary['sections'] ?? [] as $section) if (in_array($section['key'], ['equipment', 'checks', 'technical'], true)) foreach ($section['rows'] as $row) $notes[] = $row['label'].': '.$row['value'];
			if ($machine && !$item) { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_ITEM_CHANGED', [$machine['sku']]); $warnings[] = 'item_unavailable'; }
			// An article blocked for sale is not taken into the draft; the draft is still created and names the missing article.
			$blocked = [];
			if ($item && Items_Model_Entity_Item::tradeBlocked($item, 'sales')) {
				$blocked[] = $item['title'].' ('.$item['sku'].')';
				$notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_ITEM_BLOCKED', [$blocked[0]]);
				$item = null;
			}

			$quoteDb = (new Sales_Model_DbTable_Quote())->setClientId($this->salesClientId);
			$quoteId = $quoteDb->create($quoteData);

			if ($item) {
				$quantity = (float)$this->first($data, ['quantity', 'menge', 'qty']);
				if ($quantity <= 0) $quantity = 1;
				// Same base price and currency as a regular item position; a missing price is flagged and blocks finalization.
				$price = (float)($item['price'] ?? 0);
				$currency = (string)($item['currency'] ?: $quoteData['currency']);
				$rule = null;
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
				} else {
					// Without a documented price the machine starts like a position added by hand: the valid special price when it
					// is cheaper, otherwise the list price with the customer's rule.
					$start = Sales_Service_CustomerPrice::start($item, $price, $this->getContact($contactId), date('Y-m-d'));
					$price = $start['price'];
					$rule = $start['rule'];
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
					'description' => implode("\n\n", array_filter([trim((string)($item['description'] ?? '')), $machine ? $this->technicalDescription($summary, $machine) : ''], 'strlen')),
					'price' => $price,
					'taxrate' => $taxrate,
					'quantity' => $quantity,
					'total' => $price * $quantity,
					'currency' => $currency,
					'uom' => $uom,
				]);
				if ($rule) (new Items_Model_DbTable_Pricerulepos())->setClientId($this->salesClientId)->create(['module' => 'sales', 'controller' => 'quotepos', 'parentid' => $machinePosition, 'masterid' => 0, 'possetid' => 0, 'title' => $this->translate('POSITIONS_CUSTOMER_DISCOUNT'), 'amount' => $rule['amount'], 'action' => $rule['action'], 'ordering' => 1]);
				if (is_array($machine['equipment'] ?? null)) $this->addEquipment($positionDb, $quoteId, $machinePosition, $item, $machine['equipment'], $this->equipmentSettings($inquiry), $taxrate, $currency, $notes, $warnings, $blocked);
				Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($quoteId, 'sales', 'quote');
			}

			$quoteDb->updateById($quoteId, ['notes' => implode("\n", $notes)]);
			$inquiryDb->updateById($inquiryId, ['quoteid' => $quoteId]);
			$adapter->commit();
			return ['id' => $quoteId, 'created' => true] + ($warnings ? ['warnings' => $warnings] : []) + ($blocked ? ['blocked' => $blocked] : []);
		} catch (Exception $e) {
			$adapter->rollBack();
			throw $e;
		}
	}

	// Chosen equipment of a public selection as sub-positions of the machine, like the regular option takeover. Each documented
	// choice is compared with today's offer of the article (maintained options of the item client and the current form rules):
	// an unchanged option, also after a pure change of its group, is taken over at the documented price (on request at 0, a price
	// maintained today only as a proposal). A changed package content, unit or technical assignment, an ambiguous or no longer
	// available option stays an open position without price until it is deliberately decided; the internal notes name the
	// documented wish and today's version separately. Standard equipment and package components are not charged again.
	private function addEquipment(Sales_Model_DbTable_Quotepos $positionDb, int $quoteId, int $masterId, array $item, array $equipment, array $settings, float $taxrate, string $currency, array &$notes, array &$warnings, array &$blocked): void
	{
		$itemId = (int)$item['id'];
		$groups = (new Items_Model_DbTable_Itemoptset())->setClientId($this->itemClientId)->getPositionSets($itemId)->toArray();
		$rows = (new Items_Model_DbTable_Itemopt())->setClientId($this->itemClientId)->getPositions($itemId)->toArray();
		$offer = (new Shops_Service_SelectionEquipment())->offer($item, null, true, $settings, [], [], '', rows: ['groups' => $groups, 'options' => $rows]);
		$current = $titles = $codes = [];
		foreach ($offer['groups'] as $group) foreach ($group['options'] as $option) $current[$option['key']] = $option;
		foreach ($groups as $group) $titles[(int)$group['id']] = trim((string)$group['title']);
		foreach ($rows as $row) if (isset($titles[(int)$row['optsetid']]) && ($code = trim((string)$row['sku'])) !== '') $codes[$code][] = $row;
		$rows = array_column($rows, null, 'id');
		// Today's option for a documented choice: the same identity, or after a pure group change the only option of the article
		// with this code that is not bound to another article. Titles and row IDs never identify an option.
		$resolve = static function(array $entry) use ($current, $titles, $codes, $itemId): array {
			if (isset($current[$entry['key']])) return ['option' => $current[$entry['key']]];
			$same = $codes[trim((string)$entry['code'])] ?? [];
			if (count($same) > 1 || ($same && !in_array((int)$same[0]['itemid'], [0, $itemId], true))) return ['reason' => 'ambiguous'];
			$key = $same ? Shops_Service_SelectionEquipment::key($titles[(int)$same[0]['optsetid']], 'code:'.trim((string)$same[0]['sku'])) : null;
			return isset($current[$key]) ? ['option' => $current[$key]] : ['reason' => 'unavailable'];
		};
		$identity = static fn(array $option): string => trim((string)$option['code']) !== '' ? 'code:'.trim((string)$option['code']) : 'title:'.trim((string)$option['title']);
		$name = static fn(array $option): string => trim((string)$option['code']) === '' || $option['code'] === $option['title'] ? (string)$option['title'] : $option['title'].' ('.$option['code'].')';
		$formatter = new Shops_Service_InquirySummary($this->locale());
		$money = fn(?float $amount): string => $amount === null ? $this->translate('INQUIRY_SUMMARY_PRICE_ON_REQUEST') : $formatter->price(['price' => $amount, 'currency' => $currency]);
		$state = fn(array $option): string => $option['status'] === 'included' ? $this->translate('INQUIRY_SUMMARY_EQUIPMENT_STANDARD') : $money($option['status'] === 'priced' ? $option['price'] / 10000 : null);
		$list = fn(array $titles): string => $titles ? $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_CONTENTS', [implode(', ', $titles)]) : '';
		$open = $contents = $replaced = [];
		// Package contents are not positions of their own; the package position names them and what they replace.
		foreach ($equipment['selected'] as $entry) if ($entry['status'] === 'package') {
			$contents[$entry['package']][] = $entry;
			$replaced[$entry['package']] = array_merge($replaced[$entry['package']] ?? [], $entry['replaces'] ?? []);
		}
		foreach ($equipment['selected'] as $entry) {
			if ($entry['status'] === 'package') continue;
			$found = $resolve($entry);
			$option = $found['option'] ?? null;
			$documented = $entry['status'] === 'priced' && $entry['price'] !== null ? (float)$entry['price'] : null;
			$today = $option ? array_map(static fn(string $key): array => $current[$key], $option['includes']) : [];
			$reasons = [];
			if ($option) {
				if (trim((string)$option['uom']) !== trim((string)($entry['uom'] ?? ''))) $reasons[] = 'UNIT';
				if (($option['technical'] ?? null) !== ($entry['technical'] ?? null)) $reasons[] = 'TECHNICAL';
				// Documented supply data (mixture, container content, quantity choice) changed since the inquiry.
				if (array_key_exists('supply', $entry) && ($option['supply'] ?? null) !== $entry['supply']) $reasons[] = 'SUPPLY';
				$before = array_map($identity, $contents[$entry['key']] ?? []); $after = array_map($identity, $today);
				sort($before); sort($after);
				if ($before !== $after) $reasons[] = 'CONTENTS';
			}
			// A medium delivery that does not match the design medium stays a separate wish to clarify.
			$fluid = isset($entry['fluid']) && !$entry['fluid']['match'] ? $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_FLUID_DEVIATES', [$entry['title'], $formatter->medium($entry['fluid']['variant']), $formatter->medium($entry['fluid']['design'])]) : '';
			if ($fluid !== '') { $notes[] = $fluid; $warnings[] = 'equipment_review'; }
			$replaces = array_values(array_unique(array_merge($entry['replaces'] ?? [], $replaced[$entry['key']] ?? [])));
			$documentedContents = $list(array_column($contents[$entry['key']] ?? [], 'title'));
			// The documented number of containers (older inquiries: one) and their content stay with the position, also when open.
			$quantity = (float)($entry['quantity'] ?? 1) > 0 ? (float)$entry['quantity'] : 1.0;
			$extra = [$replaces ? $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_REPLACES', [implode(', ', $replaces)]) : '', isset($entry['supply']) ? $formatter->supply($entry['supply'], (int)$quantity) : '', $fluid];
			$requested = $documented !== null || $entry['status'] === 'on_request' ? $formatter->line(['price' => $documented, 'quantity' => $quantity], $money) : $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_NO_PRICE');
			if (!$option || $reasons || $option['status'] === 'included') {
				// The documented wish and today's deviation side by side; without price it blocks finalization until decided.
				if (!$option) {
					$notes[] = $this->translate($found['reason'] === 'unavailable' ? 'MESSAGES_INQUIRY_QUOTE_EQUIPMENT_UNAVAILABLE' : 'MESSAGES_INQUIRY_QUOTE_EQUIPMENT_DEVIATES', [$entry['title']]);
					$warnings[] = $found['reason'] === 'unavailable' ? 'equipment_unavailable' : 'equipment_review';
				} else { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_DEVIATES', [$entry['title']]); $warnings[] = 'equipment_review'; }
				// Requested title and price, today's version and the deviation are internal sales information: they go to the
				// internal notes, the position text (printed, also without prices) keeps only the wish's contents.
				array_push($notes, ...array_filter([$this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_REQUESTED', [$name($entry), $requested]), $documentedContents,
					$option ? $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_TODAY', [$name($option), $state($option)]) : $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_TODAY_'.strtoupper($found['reason'])),
					$list(array_column($today, 'title')),
					$reasons ? $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_DEVIATION', [implode(', ', array_map(fn(string $reason): string => $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_CHANGED_'.$reason), $reasons))]) : ''], 'strlen'));
				$positionDb->addPosition(['parentid' => $quoteId, 'masterid' => $masterId, 'possetid' => 0, 'itemid' => $itemId, 'sku' => (string)$entry['code'], 'title' => (string)$entry['title'],
					'description' => implode("\n", array_filter(array_merge([$documentedContents], $extra), 'strlen')), 'price' => 0, 'taxrate' => $taxrate, 'quantity' => $quantity, 'total' => 0, 'currency' => $currency, 'uom' => (string)($entry['uom'] ?? '')]);
				continue;
			}
			$row = $rows[$option['itemoptid']];
			// An option with its own article blocked for sale is left out like a blocked machine and named in the notes.
			$linked = (int)$row['itemid'];
			$article = $linked > 0 && $linked !== $itemId ? (new Items_Model_DbTable_Item())->setClientId($this->itemClientId)->getById($linked) : null;
			if ($article && Items_Model_Entity_Item::tradeBlocked($article, 'sales')) {
				$blocked[] = $article['title'].' ('.$article['sku'].')';
				$notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_ITEM_BLOCKED', [end($blocked)]);
				continue;
			}
			$maintained = $option['status'] === 'priced' ? $option['price'] / 10000 : null;
			// The documented customer amount is the start (without shown prices the maintained one, as in the regular option
			// takeover); a wish documented on request stays open and a price maintained today is only a proposal.
			$price = $entry['status'] === 'on_request' ? 0.0 : ($documented ?? $maintained ?? 0.0);
			if ($documented !== null && $documented !== (float)$maintained) { $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_PRICE_CHANGED', [$entry['title'], $money($documented), $money($maintained)]); $warnings[] = 'price_changed'; }
			if ($entry['status'] === 'on_request' && $maintained !== null) $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_PROPOSAL', [$entry['title'], $money($maintained)]);
			if ($price <= 0) $open[] = $entry['title'];
			// A renamed option: the title the customer chose is noted internally; the position shows today's title and text.
			if (trim((string)$row['title']) !== trim((string)$entry['title'])) $notes[] = $this->translate('MESSAGES_INQUIRY_QUOTE_EQUIPMENT_RENAMED', [$row['title'], $name($entry), $requested]);
			$description = implode("\n", array_filter(array_merge([trim((string)$row['description']), $documentedContents], $extra), 'strlen'));
			$positionDb->addPosition([
				'parentid' => $quoteId,
				'masterid' => $masterId,
				'possetid' => 0,
				'itemid' => (int)$row['itemid'] ?: $itemId,
				'sku' => (string)$row['sku'],
				'title' => (string)$row['title'],
				'description' => $description,
				'price' => $price,
				'taxrate' => $taxrate,
				'quantity' => $quantity,
				'total' => $price * $quantity,
				'currency' => $currency,
				'uom' => (string)$row['uom'],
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
		$config = json_decode($this->formFields($inquiry), true);
		return (new Shops_Service_InquirySummary($this->locale()))->build(is_array($config) ? $config : [], $data, $inquiry, true);
	}

	private function formFields(array $inquiry): string
	{
		return (string)($inquiry['form_fields'] ?? (new Contacts_Model_DbTable_Inquiry())->getDetail((int)$inquiry['id'])['form_fields'] ?? '');
	}

	// Current equipment rules of the inquiry form (packages and alternatives defined there); none when the form has no valid ones.
	private function equipmentSettings(array $inquiry): array
	{
		try {
			$config = Shops_Model_FormConfig::decode($this->formFields($inquiry));
			$equipment = Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize($config), (array)($config['_settings']['selection'] ?? []))['equipment'] ?? null;
		} catch (InvalidArgumentException $e) {
			$equipment = null;
		}
		return $equipment ?? ['field' => '', 'hints' => [], 'rules' => []];
	}

	private function technicalDescription(array $summary, array $machine): string
	{
		$lines = [];
		// The customer's answers to equipment questions and the version hint (values apply to the base unit) belong to the
		// printed machine text; review points stay in the internal notes.
		foreach ($summary['sections'] as $section) {
			if (!in_array($section['key'], ['requirements', 'selected', 'checks'], true)) continue;
			foreach ($section['rows'] as $row) if (($row['key'] ?? '') !== 'price' && ($section['key'] !== 'checks' || in_array($row['key'] ?? '', ['version', 'answer'], true)) && !in_array($row['value'], [$machine['sku'], $machine['title']], true)) $lines[] = $row['label'].': '.$row['value'];
		}
		// Plain text like every position text: printed and edited as it is, one value per line.
		return implode("\n", array_merge([$this->translate('MESSAGES_INQUIRY_QUOTE_TECHNICAL')], $lines));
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
}
