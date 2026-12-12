<?php

// Staff-created product sizing without a public inquiry; it is stored as an inquiry so comparison, evidence and quote drafts are reused.
class Contacts_Service_InquirySizing
{
	public const SOURCE = 'internal';
	private const FIELDS = ['medium', 'water_outlet', 'ambient', 'required_cooling', 'reference', 'message'];
	public const MEDIA = ['water' => 'CONTACT_SIZING_MEDIUM_WATER', 'glycol' => 'CONTACT_SIZING_MEDIUM_GLYCOL', 'other' => 'CONTACT_SIZING_MEDIUM_OTHER'];

	// Fixed field definition used in place of a shop form; labels are translation keys.
	public static function config(): array
	{
		return [
			'requirements' => [
				['name' => 'medium', 'type' => 'select', 'label' => 'CONTACT_SIZING_MEDIUM', 'required' => true, 'options' => self::MEDIA],
				['name' => 'water_outlet', 'type' => 'number', 'label' => 'CONTACT_SIZING_WATER_OUTLET', 'required' => true, 'unit' => '°C', 'attribs' => ['step' => 'any']],
				['name' => 'ambient', 'type' => 'number', 'label' => 'CONTACT_SIZING_AMBIENT', 'required' => true, 'unit' => '°C', 'attribs' => ['step' => 'any']],
				['name' => 'required_cooling', 'type' => 'number', 'label' => 'CONTACT_SIZING_REQUIRED_COOLING', 'required' => true, 'unit' => 'kW', 'attribs' => ['step' => 'any', 'data-min-exclusive' => '0']],
				['name' => 'reference', 'type' => 'text', 'label' => 'CONTACT_SIZING_REFERENCE'],
				['name' => 'message', 'type' => 'textarea', 'label' => 'CONTACT_SIZING_NOTES'],
			],
			'selection' => [['name' => 'item_choice', 'type' => 'hidden']],
			'_settings' => ['selection' => ['method' => Items_Service_SelectionMethods::COOLING, 'automatic_quote' => false, 'step' => 'requirements', 'item_field' => 'item_choice', 'water_field' => 'water_outlet', 'ambient_field' => 'ambient', 'capacity_field' => 'required_cooling']],
		];
	}

	public static function configJson(): string
	{
		return json_encode(self::config(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	}

	// Only rows without shop and form carry the internal marker; public input cannot reach this state.
	public static function isInternal(array $row): bool
	{
		if ((int)($row['formid'] ?? -1) !== 0 || (int)($row['shopid'] ?? -1) !== 0) return false;
		$data = is_array($row['data'] ?? null) ? $row['data'] : json_decode((string)($row['data'] ?? ''), true);
		return is_array($data) && ($data['_source'] ?? null) === self::SOURCE;
	}

	// Only water is calculated; other media are stored for a manual sizing (see Shops_Service_InquirySelection::fluidReview).
	public static function fluidReview(array $data): bool
	{
		return ($data['medium'] ?? 'water') !== 'water';
	}

	public function canCreate(): bool
	{
		return (new Contacts_Service_InquiryTechnicalReview())->canSave();
	}

	public function create(array $input, int $contactId = 0): int
	{
		if (!$this->canCreate()) throw new RuntimeException('CONTACT_TECH_DENIED', 403);
		if ($contactId < 0 || ($contactId > 0 && !(new Contacts_Service_InquiryWorkflow())->getContact($contactId))) throw new InvalidArgumentException('CONTACT_SIZING_CUSTOMER_INVALID');
		$data = [];
		foreach (self::FIELDS as $field) {
			$value = $input[$field] ?? '';
			if (!is_string($value)) throw new InvalidArgumentException('CONTACT_SIZING_INPUT');
			$value = trim($value);
			if ($value !== '') $data[$field] = $value;
		}
		if (!isset(self::MEDIA[$data['medium'] ?? ''])) throw new InvalidArgumentException('CONTACT_SIZING_INPUT');
		// The same input contract as the public form; invalid conditions are rejected instead of stored.
		try {
			Items_Service_BergcoldSelection::inputs(['water_outlet_degC' => $data['water_outlet'] ?? '', 'ambient_degC' => $data['ambient'] ?? '', 'required_cooling_kW' => $data['required_cooling'] ?? '']);
		} catch (InvalidArgumentException|RuntimeException $e) {
			throw new InvalidArgumentException('CONTACT_SIZING_INPUT', 0, $e);
		}
		if (mb_strlen($data['reference'] ?? '') > 255 || mb_strlen($data['message'] ?? '') > 4000) throw new InvalidArgumentException('CONTACT_SIZING_INPUT');
		$data['_source'] = self::SOURCE;
		$data['_selection'] = ['method' => Items_Service_SelectionMethods::COOLING];

		return (int)(new Contacts_Model_DbTable_Inquiry())->create([
			'formid' => 0,
			'shopid' => 0,
			'token' => bin2hex(random_bytes(32)),
			'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
			'status' => 'in_progress',
			'contactid' => $contactId ?: null,
		]);
	}
}
