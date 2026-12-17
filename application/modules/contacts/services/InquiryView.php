<?php

class Contacts_Service_InquiryView
{
	private const LABELS = [
		'name' => 'CONTACT_INQUIRIES_NAME',
		'company' => 'CONTACT_INQUIRIES_COMPANY',
		'firma' => 'CONTACT_INQUIRIES_COMPANY',
		'name1' => 'CONTACT_INQUIRIES_COMPANY',
		'firstname' => 'CONTACT_INQUIRIES_FIRSTNAME',
		'vorname' => 'CONTACT_INQUIRIES_FIRSTNAME',
		'lastname' => 'CONTACT_INQUIRIES_LASTNAME',
		'nachname' => 'CONTACT_INQUIRIES_LASTNAME',
		'email' => 'CONTACT_INQUIRIES_EMAIL',
		'phone' => 'CONTACT_INQUIRIES_PHONE',
		'subject' => 'CONTACT_INQUIRIES_SUBJECT',
		'message' => 'CONTACT_INQUIRIES_MESSAGE',
		'privacy' => 'CONTACT_INQUIRIES_PRIVACY',
	];

	public function build(array $row): array
	{
		$data = json_decode((string)($row['data'] ?? ''), true);
		$data = is_array($data) ? $data : [];
		$definitions = $this->getDefinitions((string)($row['form_fields'] ?? ''));
		$config = json_decode((string)($row['form_fields'] ?? ''), true);
		$config = is_array($config) ? $config : [];
		$selectionField = Items_Service_SelectionMethods::cooling($config['_settings']['selection']['method'] ?? '') ? ($config['_settings']['selection']['item_field'] ?? null) : null;
		$fields = [];

		foreach ($data as $name => $value) {
			if (in_array($name, ['origin', 'source_path', '_source', '_quote', '_shipping', '_order', '_positions', '_fields'], true) || $name === $selectionField) continue;

			if($name === '_selection') {
				$fields[] = ['name' => 'selection_review', 'label' => 'CONTACT_SELECTION_REVIEW', 'value' => !empty($value['eligible']) ? 'CONTACT_SELECTION_ALLOWED' : 'CONTACT_SELECTION_MANUAL', 'value_args' => [implode(', ', (array)($value['reasons'] ?? []))], 'translate_value' => true];
				continue;
			}
			// The definition stored with the answer takes precedence; an answer to a field that no longer exists keeps its raw value, marked.
			$definition = is_array($data['_fields'][$name] ?? null) ? $data['_fields'][$name] : ($definitions[$name] ?? []);
			$formatted = $this->formatValue($value, $definition);
			$fields[] = [
				'name' => (string)$name,
				'label' => (string)($definition['label'] ?? self::LABELS[$name] ?? $this->humanize((string)$name)),
				'value' => $formatted['value'],
				'unit' => (string)($definition['unit'] ?? ''),
				'translate_value' => $formatted['translate'],
				'removed' => !$definition && $definitions && !isset(self::LABELS[$name]) && !in_array($name, ['sku', 'titel'], true),
			];
		}

		$row['data'] = $data;
		$row['fields'] = $fields;
		$translator = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
		$locale = $translator instanceof DEEC_Translate ? $translator->getLocale() : 'de_DE';
		$summary = (new Shops_Service_InquirySummary($locale))->build($config, $data, $row, true);
		$row['selection'] = ['sections' => array_values(array_filter($summary['sections'], static fn($section) => in_array($section['key'], ['selected', 'equipment', 'checks', 'technical'], true))), 'notes' => $summary['notes'], 'machine' => $summary['machine']];
		$row['notifications'] = array_map([$this, 'notification'], (array)($row['notifications'] ?? []));
		$row['origin'] = (string)($data['origin'] ?? ((int)($row['formid'] ?? 0) > 0 ? 'technical_inquiry' : 'contact'));
		$row['source_path'] = (string)($data['source_path'] ?? '');
		$row['inquiry_type'] = (int)($row['formid'] ?? 0) > 0
			? ((string)($row['form_title'] ?? '') ?: 'CONTACT_INQUIRIES_TYPE_TECHNICAL')
			: 'CONTACT_INQUIRIES_TYPE_CONTACT';
		$row['translate_inquiry_type'] = (int)($row['formid'] ?? 0) === 0 || (string)($row['form_title'] ?? '') === '';
		$row['internal'] = Contacts_Service_InquirySizing::isInternal($row);
		if ($row['internal']) $row['inquiry_type'] = 'CONTACT_INQUIRIES_INTERNAL_SIZING';

		return $row;
	}

	// SMTP acceptance is not delivery: only a provider delivery event confirms receipt by the recipient server.
	private function notification(array $message): array
	{
		$status = match (true) {
			$message['deliverystatus'] === 'blocked' || $message['response'] === 'blocked' => 'BLOCKED',
			in_array($message['deliverystatus'], ['delivered', 'bounce', 'complaint'], true) => strtoupper((string)$message['deliverystatus']),
			$message['response'] === 'sent' => 'ACCEPTED',
			$message['response'] === 'pending' => 'PENDING',
			default => 'FAILED',
		};
		$detail = (string)($status === 'BLOCKED' ? $message['deliveryresponse'] : ($status === 'FAILED' ? $message['response'] : ($status === 'BOUNCE' ? $message['deliveryresponse'] : '')));
		return [
			'id' => (int)$message['id'],
			'role' => strcasecmp(trim((string)$message['recipient']), trim((string)$message['sender'])) === 0 ? 'CONTACT_INQUIRIES_MAIL_INTERNAL' : 'CONTACT_INQUIRIES_MAIL_CUSTOMER',
			'recipient' => (string)$message['recipient'],
			'sent' => (string)$message['messagesent'],
			'status' => 'CONTACT_INQUIRIES_MAIL_'.$status,
			'detail' => $detail,
			'translate_detail' => str_starts_with($detail, 'MESSAGES_EMAIL_BLOCKED'),
		];
	}

	private function getDefinitions(string $json): array
	{
		$config = json_decode($json, true);

		if (!is_array($config)) return [];

		$definitions = [];

		foreach ($config as $fields) {
			$this->collectDefinitions(is_array($fields) ? $fields : [], $definitions);
		}

		return $definitions;
	}

	private function collectDefinitions(array $fields, array &$definitions): void
	{
		foreach ($fields as $field) {
			if (!is_array($field) || empty($field['name'])) continue;

			$definitions[(string)$field['name']] = $field;

			foreach ((array)($field['depends'] ?? []) as $dependentFields) {
				$this->collectDefinitions(is_array($dependentFields) ? $dependentFields : [], $definitions);
			}
		}
	}

	private function formatValue($value, array $definition): array
	{
		if (is_array($value)) {
			$value = implode(', ', array_map(static function ($item): string {
				if (is_scalar($item) || $item === null) return (string)$item;
				$json = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
				return $json === false ? '' : $json;
			}, $value));
		}

		$value = (string)$value;
		$options = is_array($definition['options'] ?? null) ? $definition['options'] : [];

		return isset($options[$value])
			? ['value' => (string)$options[$value], 'translate' => true]
			: ['value' => $value, 'translate' => false];
	}

	private function humanize(string $name): string
	{
		return ucfirst(str_replace(['_', '-'], ' ', $name));
	}
}
