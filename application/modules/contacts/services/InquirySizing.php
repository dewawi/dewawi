<?php

// Staff-created product sizing without a public inquiry; it is stored as an inquiry so comparison, evidence and quote drafts are reused.
class Contacts_Service_InquirySizing
{
	public const SOURCE = 'internal';
	private const FIELDS = ['medium', 'glycol_type', 'glycol_concentration', 'water_outlet', 'ambient', 'required_cooling', 'temperature_spread', 'return_temperature', 'volume_flow', 'external_pressure', 'reference', 'message'];
	// Optional operating details; empty fields keep the machine's standard hydraulic design.
	public const HYDRAULIC_FIELDS = ['temperature_spread', 'return_temperature', 'volume_flow', 'external_pressure'];
	public const MEDIA = ['water' => 'CONTACT_SIZING_MEDIUM_WATER', 'glycol' => 'CONTACT_SIZING_MEDIUM_GLYCOL', 'other' => 'CONTACT_SIZING_MEDIUM_OTHER'];
	public const GLYCOL_TYPES = ['ethylene' => 'CONTACT_SIZING_GLYCOL_ETHYLENE', 'propylene' => 'CONTACT_SIZING_GLYCOL_PROPYLENE'];

	// Fixed field definition used in place of a shop form; labels are translation keys.
	public static function config(): array
	{
		return [
			'requirements' => [
				['name' => 'medium', 'type' => 'select', 'label' => 'CONTACT_SIZING_MEDIUM', 'required' => true, 'options' => self::MEDIA],
				['name' => 'glycol_type', 'type' => 'select', 'label' => 'CONTACT_SIZING_GLYCOL_TYPE', 'options' => self::GLYCOL_TYPES, 'depends_on' => 'medium', 'depends_value' => 'glycol'],
				['name' => 'glycol_concentration', 'type' => 'number', 'label' => 'CONTACT_SIZING_GLYCOL_CONCENTRATION', 'unit' => '%', 'attribs' => ['step' => 'any'], 'depends_on' => 'medium', 'depends_value' => 'glycol'],
				['name' => 'water_outlet', 'type' => 'number', 'label' => 'CONTACT_SIZING_WATER_OUTLET', 'required' => true, 'unit' => '°C', 'attribs' => ['step' => 'any']],
				['name' => 'ambient', 'type' => 'number', 'label' => 'CONTACT_SIZING_AMBIENT', 'required' => true, 'unit' => '°C', 'attribs' => ['step' => 'any']],
				['name' => 'required_cooling', 'type' => 'number', 'label' => 'CONTACT_SIZING_REQUIRED_COOLING', 'required' => true, 'unit' => 'kW', 'attribs' => ['step' => 'any', 'data-min-exclusive' => '0']],
				['name' => 'temperature_spread', 'type' => 'number', 'label' => 'CONTACT_SIZING_TEMPERATURE_SPREAD', 'unit' => 'K', 'attribs' => ['step' => 'any', 'data-min-exclusive' => '0']],
				['name' => 'return_temperature', 'type' => 'number', 'label' => 'CONTACT_SIZING_RETURN_TEMPERATURE', 'unit' => '°C', 'attribs' => ['step' => 'any']],
				['name' => 'volume_flow', 'type' => 'number', 'label' => 'CONTACT_SIZING_VOLUME_FLOW', 'unit' => 'm³/h', 'attribs' => ['step' => 'any', 'data-min-exclusive' => '0']],
				['name' => 'external_pressure', 'type' => 'number', 'label' => 'CONTACT_SIZING_EXTERNAL_PRESSURE', 'unit' => 'bar', 'attribs' => ['step' => 'any', 'data-min-exclusive' => '0']],
				['name' => 'reference', 'type' => 'text', 'label' => 'CONTACT_SIZING_REFERENCE'],
				['name' => 'message', 'type' => 'textarea', 'label' => 'CONTACT_SIZING_NOTES'],
			],
			'selection' => [['name' => 'item_choice', 'type' => 'hidden']],
			'_settings' => ['selection' => ['method' => Items_Service_SelectionMethods::COOLING, 'automatic_quote' => false, 'step' => 'requirements', 'item_field' => 'item_choice', 'water_field' => 'water_outlet', 'ambient_field' => 'ambient', 'capacity_field' => 'required_cooling',
				'fluid' => ['medium_field' => 'medium', 'water' => ['water'], 'glycol' => ['glycol'], 'type_field' => 'glycol_type', 'types' => ['ethylene' => 'ethylene_glycol_water', 'propylene' => 'propylene_glycol_water'],
					'concentration_field' => 'glycol_concentration', 'concentration_basis' => 'mass_fraction'],
				'hydraulics' => ['spread_field' => 'temperature_spread', 'return_field' => 'return_temperature', 'flow_field' => 'volume_flow', 'pressure_field' => 'external_pressure']]],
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

	// Calculation inputs of an internal sizing, or null for a manual sizing (another medium or an incomplete water-glycol mixture).
	// Sizings saved before the medium field existed were water sizings.
	public static function inputs(array $data): ?array
	{
		$config = self::config(); $steps = Shops_Model_FormConfig::normalize($config);
		$settings = Shops_Model_FormConfig::bergcoldSettings($steps, $config['_settings']['selection']);
		return Shops_Service_InquirySelection::coolingInputs(array_column($steps['requirements'], null, 'name'), $settings, $data + ['medium' => 'water']);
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
		// Glycol details belong to a water-glycol mixture only; an incomplete mixture is stored for a manual sizing.
		if ($data['medium'] !== 'glycol') unset($data['glycol_type'], $data['glycol_concentration']);
		$concentration = Shops_Service_InquirySelection::decimal($data['glycol_concentration'] ?? '1');
		if ((isset($data['glycol_type']) && !isset(self::GLYCOL_TYPES[$data['glycol_type']])) || $concentration === null || $concentration <= 0 || $concentration > 100) throw new InvalidArgumentException('CONTACT_SIZING_INPUT');
		// The same input contract as the public form; invalid conditions are rejected instead of stored.
		try {
			Items_Service_BergcoldSelection::inputs(self::inputs(['medium' => 'water'] + $data) ?? []);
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
