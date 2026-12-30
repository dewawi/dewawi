<?php

class Shops_Model_FormConfig
{
	protected Shops_Model_DbTable_Inquiryform $_inquiryformDb;

	public function __construct(?Shops_Model_DbTable_Inquiryform $inquiryformDb = null)
	{
		$this->_inquiryformDb = $inquiryformDb ?? new Shops_Model_DbTable_Inquiryform();
	}

	public function getConfig(int $formId): array
	{
		$row = $this->_inquiryformDb->getInquiryform($formId);
		if(!$row) return [];
		try {
			return self::normalize(self::decode((string)($row['fields'] ?? '')));
		} catch(InvalidArgumentException $e) {
			error_log('Invalid inquiry form '.$formId.': '.$e->getMessage());
			return [];
		}
	}

	public static function decode(string $json): array
	{
		$config = json_decode($json, true);
		if(!is_array($config) || json_last_error() !== JSON_ERROR_NONE) throw new InvalidArgumentException('Invalid form JSON');
		return $config;
	}

	public static function normalize(array $config): array
	{
		$steps = [];
		$names = [];
		foreach($config as $step => $fields) {
			if($step === '_settings') {
				if(!is_array($fields)) throw new InvalidArgumentException('Invalid form settings');
				continue;
			}
			if(!is_array($fields) || !$fields) throw new InvalidArgumentException('Invalid form step');
			$steps[$step] = [];
			self::collectFields($fields, $steps[$step], $names);
			$byName = array_column($steps[$step], null, 'name');
			foreach($steps[$step] as &$definition) {
				if(isset($definition['depends_on']) && isset($byName[$definition['depends_on']])) {
					$value = $definition['depends_value'];
					$values = array_map(static fn($trigger): string => self::dependencyValue($byName[$definition['depends_on']], $trigger), (array)$value);
					$definition['depends_value'] = is_array($value) ? array_values(array_unique($values)) : $values[0];
				}
				$field = $definition;
				$visited = [$field['name']];
				while(isset($field['depends_on'])) {
					$parent = $field['depends_on'];
					if(!isset($byName[$parent]) || in_array($parent, $visited, true)) throw new InvalidArgumentException('Invalid or cyclic field dependency');
					$visited[] = $parent;
					foreach((array)$field['depends_value'] as $trigger) self::dependencyValue($byName[$parent], $trigger);
					$field = $byName[$parent];
				}
			}
			unset($definition);
		}
		if(($config['_settings']['selection']['method'] ?? '') === 'catalog') self::catalogSettings($steps, $config['_settings']['selection']);
		if(($config['_settings']['selection']['method'] ?? '') === 'variant_config') self::variantSettings($steps, $config['_settings']['selection']);
		if(Items_Service_SelectionMethods::cooling($config['_settings']['selection']['method'] ?? '')) self::bergcoldSettings($steps, $config['_settings']['selection']);
		return $steps;
	}

	// Names of the progress steps where their meaning is certain: operating data, model with its equipment in one step and the
	// contact details of a cooling selection; any other form (e.g. separate model and equipment steps) gets none.
	public static function stepNames(array $config): array
	{
		$selection = $config['_settings']['selection'] ?? [];
		$steps = self::normalize($config);
		$order = array_map('strval', array_keys($steps));
		if(count($order) !== 3 || !Items_Service_SelectionMethods::cooling($selection['method'] ?? '') || !isset($selection['publication_key']) || ($selection['step'] ?? null) !== $order[0]
			|| (string)($selection['equipment']['step'] ?? '') !== $order[1] || !in_array($selection['item_field'] ?? null, array_column($steps[$order[1]], 'name'), true)) return [];
		return array_combine($order, ['OPERATING', 'SELECTION', 'CONTACT']);
	}

	public static function bergcoldSettings(array $steps, array $selection): array
	{
		if(array_diff(array_keys($selection), ['method', 'automatic_quote', 'step', 'item_field', 'water_field', 'ambient_field', 'capacity_field', 'catalog_key', 'catalog_revision', 'catalog_sha256', 'publication_key', 'storage', 'configuration_key', 'configuration_revision', 'configuration_sha256', 'configuration_formid', 'explanations', 'equipment', 'fluid', 'hydraulics']) || ($selection['automatic_quote'] ?? false) !== false) throw new InvalidArgumentException('BERGCOLD selection requires manual review');
		$order = array_map('strval', array_keys($steps)); $step = $selection['step'] ?? ''; $fields = $locations = [];
		if(!is_string($step) || !isset($steps[$step]) || $step === end($order)) throw new InvalidArgumentException('Invalid BERGCOLD selection step');
		foreach($steps as $id => $definitions) foreach($definitions as $field) { $fields[$field['name']] = $field; $locations[$field['name']] = (string)$id; }
		$names = [];
		foreach(['water_field' => '°C', 'ambient_field' => '°C', 'capacity_field' => 'kW'] as $key => $unit) {
			$name = $selection[$key] ?? '';
			if(!is_string($name) || !isset($fields[$name]) || $fields[$name]['type'] !== 'number' || empty($fields[$name]['required']) || isset($fields[$name]['depends_on']) || isset($fields[$name]['format']) || ($fields[$name]['unit'] ?? '') !== $unit || array_search($locations[$name], $order, true) > array_search($step, $order, true) || in_array($name, $names, true)) throw new InvalidArgumentException('Invalid BERGCOLD input field');
			$names[] = $name;
		}
		$itemField = $selection['item_field'] ?? '';
		if(!is_string($itemField) || !isset($fields[$itemField]) || $fields[$itemField]['type'] !== 'hidden' || array_search($locations[$itemField], $order, true) <= array_search($step, $order, true) || isset($fields[$itemField]['depends_on']) || !empty($fields[$itemField]['required']) || !empty($fields[$itemField]['default']) || !empty($fields[$itemField]['value'])) throw new InvalidArgumentException('Invalid BERGCOLD identity field');
		if(isset($selection['storage']) && !in_array($selection['storage'], ['database','legacy_file'], true)) throw new InvalidArgumentException('Unknown selection storage');
		if(($selection['storage'] ?? null) === 'database') {
			(new Items_Service_SelectionMethods())->definition((string)($selection['method'] ?? ''));
			(new Items_Service_TechnicalSchema())->fields((object)array_intersect_key($selection, array_flip(['configuration_key','configuration_revision','configuration_sha256','configuration_formid','publication_key'])), ['configuration_key' => 'key', 'configuration_revision' => 'int', 'configuration_sha256' => 'hash', 'configuration_formid' => 'int', 'publication_key' => 'key']);
		} elseif(array_intersect_key($selection, array_flip(['configuration_key','configuration_revision','configuration_sha256','configuration_formid']))) throw new InvalidArgumentException('Ambiguous selection storage');
		// Unpublished forms need only field mappings; administration generates publication bindings.
		if(array_intersect_key($selection, array_flip(in_array($selection['storage'] ?? null,['database','legacy_file'],true) ? ['catalog_key','catalog_revision','catalog_sha256'] : ['catalog_key','catalog_revision','catalog_sha256','publication_key']))) (new Items_Service_TechnicalSchema())->fields((object)['key' => $selection['catalog_key'] ?? null, 'revision' => $selection['catalog_revision'] ?? null, 'hash' => $selection['catalog_sha256'] ?? null], ['key' => 'key', 'revision' => 'int', 'hash' => 'hash']);
		if(isset($selection['publication_key'])) (new Items_Service_TechnicalSchema())->fields((object)['key' => $selection['publication_key']], ['key' => 'key']);
		if(isset($selection['explanations'])) {
			$explanations = $selection['explanations']; $known = (new Items_Service_SelectionMethods())->definition((string)($selection['method'] ?? ''))['explanations'] ?? [];
			if(!is_array($explanations) || !$explanations || array_is_list($explanations) || array_diff_key($explanations, $known) || array_filter($explanations, static fn($text): bool => !is_string($text) || trim($text) === '' || mb_strlen($text) > 1000)) throw new InvalidArgumentException('Invalid selection explanations');
		}
		// Optional public equipment choice behind the model choice (see Shops_Service_SelectionEquipment).
		if(isset($selection['equipment'])) $selection['equipment'] = Shops_Service_SelectionEquipment::settings($steps, is_array($selection['equipment']) ? $selection['equipment'] : [], $itemField);
		if(isset($selection['fluid'])) $selection['fluid'] = self::fluidSettings($fields, $locations, $order, $step, $selection['fluid']);
		if(isset($selection['hydraulics'])) $selection['hydraulics'] = self::hydraulicSettings($fields, $locations, $order, $step, $selection['hydraulics'], $names);
		return $selection + ['automatic_quote' => false];
	}

	// Optional hydraulic details of a cooling selection (Shops_Service_InquirySelection::HYDRAULIC_INPUTS): optional number fields
	// with their unit, at or before the selection step (e.g. behind an "advanced operating conditions" checkbox).
	private static function hydraulicSettings(array $fields, array $locations, array $order, string $step, $hydraulics, array $used): array
	{
		$units = ['spread_field' => 'K', 'return_field' => '°C', 'flow_field' => 'm³/h', 'pressure_field' => 'bar'];
		if(!is_array($hydraulics) || !$hydraulics || array_diff(array_keys($hydraulics), array_keys($units))) throw new InvalidArgumentException('Invalid hydraulic settings');
		foreach($hydraulics as $key => $name) {
			if(!is_string($name) || !isset($fields[$name]) || $fields[$name]['type'] !== 'number' || !empty($fields[$name]['required']) || isset($fields[$name]['format']) || ($fields[$name]['unit'] ?? '') !== $units[$key]
				|| array_search($locations[$name], $order, true) > array_search($step, $order, true) || in_array($name, $used, true)) throw new InvalidArgumentException('Invalid hydraulic field');
			$used[] = $name;
		}
		return $hydraulics;
	}

	// Optional water-glycol inputs of a cooling selection: explicit option values of the existing medium, glycol type and concentration
	// fields, and the concentration basis (fixed per form or chosen in a field). Without them a medium other than water needs a manual sizing.
	private static function fluidSettings(array $fields, array $locations, array $order, string $step, $fluid): array
	{
		$keys = ['medium_field', 'water', 'glycol', 'type_field', 'types', 'concentration_field', 'concentration_basis', 'basis_field', 'bases'];
		if(!is_array($fluid) || array_diff(array_keys($fluid), $keys) || isset($fluid['concentration_basis']) === isset($fluid['basis_field']) || isset($fluid['basis_field']) !== isset($fluid['bases'])) throw new InvalidArgumentException('Invalid fluid settings');
		$field = function(string $key, array $types) use ($fluid, $fields, $locations, $order, $step): array {
			$name = $fluid[$key] ?? null;
			if(!is_string($name) || !isset($fields[$name]) || !in_array($fields[$name]['type'], $types, true) || array_search($locations[$name], $order, true) > array_search($step, $order, true)) throw new InvalidArgumentException('Invalid fluid field');
			return $fields[$name];
		};
		// Lists name option values; maps assign option values to the calculation's mixture or basis.
		$values = function(array $field, $map, array $allowed = []): void {
			if(!is_array($map) || !$map || array_is_list($map) === (bool)$allowed) throw new InvalidArgumentException('Invalid fluid values');
			foreach($map as $key => $target) {
				$value = $allowed ? $key : $target;
				if((!is_string($value) && !is_int($value)) || !array_key_exists((string)$value, $field['options'] ?? []) || ($allowed && !in_array($target, $allowed, true))) throw new InvalidArgumentException('Invalid fluid values');
			}
		};
		$medium = $field('medium_field', ['select', 'radio']);
		$values($medium, $fluid['water'] ?? null); $values($medium, $fluid['glycol'] ?? null);
		if(array_intersect(array_map('strval', $fluid['water']), array_map('strval', $fluid['glycol']))) throw new InvalidArgumentException('Ambiguous fluid values');
		$values($field('type_field', ['select', 'radio']), $fluid['types'] ?? null, Items_Service_FluidCorrection::MIXTURES);
		$concentration = $field('concentration_field', ['number']);
		if(($concentration['unit'] ?? '') !== '%' || isset($concentration['format'])) throw new InvalidArgumentException('Invalid fluid concentration field');
		if(isset($fluid['basis_field'])) $values($field('basis_field', ['select', 'radio']), $fluid['bases'], Items_Service_FluidCorrection::BASES);
		elseif(!in_array($fluid['concentration_basis'], Items_Service_FluidCorrection::BASES, true)) throw new InvalidArgumentException('Invalid fluid concentration basis');
		$fluid['water'] = array_map('strval', $fluid['water']); $fluid['glycol'] = array_map('strval', $fluid['glycol']);
		return $fluid;
	}

	public static function variantSettings(array $steps, array $selection): array
	{
		if(array_diff(array_keys($selection), ['method', 'automatic_quote', 'base_field', 'step', 'variant_field', 'quantity_field', 'bases'])) throw new InvalidArgumentException('Unknown variant selection setting');
		$fields = $fieldSteps = [];
		$order = array_map('strval', array_keys($steps));
		foreach($steps as $step => $definitions) foreach($definitions as $field) {
			if($field['name'] === 'preview') throw new InvalidArgumentException('Reserved variant preview field');
			$fields[$field['name']] = $field;
			$fieldSteps[$field['name']] = (string)$step;
		}
		$baseField = $selection['base_field'] ?? '';
		$variantField = $selection['variant_field'] ?? '';
		$step = $selection['step'] ?? '';
		foreach([$baseField, $variantField, $step] as $name) if(!is_string($name) || $name === '') throw new InvalidArgumentException('Missing variant field or step');
		if(!isset($steps[$step], $fields[$baseField], $fields[$variantField]) || $step === end($order)
			|| array_search($fieldSteps[$baseField], $order, true) >= array_search($step, $order, true)
			|| $fieldSteps[$variantField] !== $step || $fields[$baseField]['type'] !== 'select' || empty($fields[$baseField]['required'])
			|| $fields[$variantField]['type'] !== 'hidden' || !empty($fields[$variantField]['required'])) throw new InvalidArgumentException('Invalid variant selection steps');
		foreach([$baseField, $variantField] as $name) if(isset($fields[$name]['depends_on']) || !empty($fields[$name]['default']) || !empty($fields[$name]['value'])) throw new InvalidArgumentException('Variant identity fields must be unconditional and empty');
		$quantityField = $selection['quantity_field'] ?? null;
		if($quantityField !== null && (!is_string($quantityField) || !isset($fields[$quantityField]) || $fieldSteps[$quantityField] !== $step || $fields[$quantityField]['type'] !== 'number' || isset($fields[$quantityField]['depends_on']))) throw new InvalidArgumentException('Invalid variant quantity field');
		$bases = $selection['bases'] ?? [];
		if(!is_array($bases) || !$bases || count($bases) > 20) throw new InvalidArgumentException('Invalid variant base mappings');
		$positiveId = static fn($id): bool => (is_int($id) || is_string($id)) && (bool)filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$baseIds = [];
		foreach($bases as $value => $base) {
			if((string)$value === '' || !array_key_exists($value, $fields[$baseField]['options']) || !is_array($base)
				|| array_diff(array_keys($base), ['itemid', 'included_options', 'option_fields']) || !$positiveId($base['itemid'] ?? null)
				|| in_array((int)$base['itemid'], $baseIds, true)) throw new InvalidArgumentException('Invalid or duplicate variant base');
			$baseIds[] = (int)$base['itemid'];
			$fixed = $base['included_options'] ?? [];
			if(!is_array($fixed) || array_values($fixed) !== $fixed || count($fixed) > 24 || count(array_unique($fixed, SORT_REGULAR)) !== count($fixed)) throw new InvalidArgumentException('Invalid fixed variant options');
			foreach($fixed as $id) if(!$positiveId($id)) throw new InvalidArgumentException('Invalid fixed variant option ID');
			$mappings = $base['option_fields'] ?? [];
			if(!is_array($mappings) || count($mappings) > 12) throw new InvalidArgumentException('Invalid variant option fields');
			foreach($mappings as $name => $mapping) {
				if(!isset($fields[$name]) || $fieldSteps[$name] !== $step || $fields[$name]['type'] !== 'select' || isset($fields[$name]['depends_on'])
					|| !is_array($mapping) || array_diff(array_keys($mapping), ['group_id', 'role', 'choices', 'exclusivity', 'compatibility_verified'])
					|| !$positiveId($mapping['group_id'] ?? null) || !in_array($mapping['role'] ?? '', ['variant', 'additional'], true)
					|| (isset($mapping['exclusivity']) && !in_array($mapping['exclusivity'], ['single', 'multiple'], true))
					|| (isset($mapping['compatibility_verified']) && !is_bool($mapping['compatibility_verified']))) throw new InvalidArgumentException('Invalid variant option mapping');
				$choices = $mapping['choices'] ?? [];
				if(!is_array($choices) || !$choices || count($choices) > 24) throw new InvalidArgumentException('Invalid variant choices');
				$ids = [];
				foreach($choices as $choice => $id) {
					if((string)$choice === '' || !array_key_exists($choice, $fields[$name]['options']) || ($id !== null && (!$positiveId($id) || in_array((int)$id, $ids, true)))) throw new InvalidArgumentException('Invalid or duplicate variant choice');
					if($id !== null) $ids[] = (int)$id;
				}
			}
		}
		return ['base_field' => $baseField, 'variant_field' => $variantField, 'step' => $step, 'quantity_field' => $quantityField, 'bases' => $bases];
	}

	public static function catalogSettings(array $steps, array $selection): array
	{
		$step = (string)($selection['step'] ?? array_key_first($steps));
		$stepIds = array_map('strval', array_keys($steps));
		if(!isset($steps[$step]) || $step === end($stepIds)) throw new InvalidArgumentException('Catalog selection needs a following form step');
		$fields = $inputFields = [];
		foreach($steps as $id => $definitions) foreach($definitions as $field) {
			$fields[$field['name']] = $field;
			if(array_search((string)$id, $stepIds, true) <= array_search($step, $stepIds, true)) $inputFields[$field['name']] = $field;
		}
		$itemField = $selection['item_field'] ?? 'itemid';
		if(!is_string($itemField) || !isset($fields[$itemField]) || isset($inputFields[$itemField]) || $fields[$itemField]['type'] !== 'hidden'
			|| isset($fields[$itemField]['depends_on']) || !empty($fields[$itemField]['required']) || !empty($fields[$itemField]['default']) || !empty($fields[$itemField]['value'])) throw new InvalidArgumentException('Invalid catalog item field');
		$categories = $selection['categories'] ?? [];
		if(!is_array($categories) || !$categories || count($categories) > 20 || array_values($categories) !== $categories) throw new InvalidArgumentException('Invalid catalog categories');
		foreach($categories as $id) if((!is_int($id) && !is_string($id)) || !filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) throw new InvalidArgumentException('Invalid catalog category ID');
		$limit = $selection['limit'] ?? 12;
		if(!is_int($limit) || $limit < 1 || $limit > 24 || (isset($selection['include_subcategories']) && !is_bool($selection['include_subcategories']))) throw new InvalidArgumentException('Invalid catalog result bounds');
		$filters = $selection['filters'] ?? [];
		if(!is_array($filters) || array_values($filters) !== $filters || count($filters) > 10) throw new InvalidArgumentException('Invalid catalog filters');
		foreach($filters as &$filter) {
			if(!is_array($filter) || array_diff(array_keys($filter), ['field', 'values', 'value_map', 'attribute', 'attrkey', 'condition', 'column', 'type', 'operator', 'unit', 'set_id', 'label'])) throw new InvalidArgumentException('Unknown catalog filter setting');
			if(!is_string($filter['attribute'] ?? null) || trim($filter['attribute']) === '' || strlen($filter['attribute']) > 255
				|| !in_array($filter['column'] ?? '', ['value', 'description'], true) || !in_array($filter['type'] ?? '', ['text', 'number'], true)
				|| !in_array($filter['operator'] ?? '', $filter['type'] === 'number' ? ['eq', 'gte', 'lte'] : ['eq'], true)) throw new InvalidArgumentException('Invalid catalog attribute comparison');
			if(($filter['type'] === 'number' && !array_key_exists('unit', $filter)) || (array_key_exists('unit', $filter) && (!is_string($filter['unit']) || strlen($filter['unit']) > 32))) throw new InvalidArgumentException('Explicit catalog units are required');
			$filter['unit'] = trim($filter['unit'] ?? '');
			if(isset($filter['set_id']) && ((!is_int($filter['set_id']) && !is_string($filter['set_id'])) || filter_var($filter['set_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false)) throw new InvalidArgumentException('Invalid catalog attribute group');
			if(isset($filter['label']) && (!is_string($filter['label']) || strlen($filter['label']) > 255)) throw new InvalidArgumentException('Invalid catalog filter label');
			// The attribute by its key, so that a renamed title still filters; 'attribute' stays its title, label and fallback.
			if(array_key_exists('attrkey', $filter) && (!is_string($filter['attrkey']) || !preg_match(Items_Service_AttributeIdentity::KEY, $filter['attrkey']))) throw new InvalidArgumentException('Invalid catalog attribute key');
			// The value at one reference condition, by its key, for attributes with several values such as operating points.
			if(array_key_exists('condition', $filter) && (!is_string($filter['condition']) || !preg_match(Items_Service_AttributeIdentity::KEY, $filter['condition']))) throw new InvalidArgumentException('Invalid catalog reference condition');
			if(isset($filter['field']) === isset($filter['values'])) throw new InvalidArgumentException('Catalog filter needs a field or fixed values');
			if(isset($filter['field'])) {
				$name = $filter['field'];
				if(!is_string($name) || !isset($inputFields[$name]) || trim((string)($inputFields[$name]['unit'] ?? '')) !== $filter['unit']) throw new InvalidArgumentException('Invalid catalog input mapping or unit');
			}
			if(isset($filter['value_map']) && (!isset($filter['field']) || !is_array($filter['value_map']) || !$filter['value_map'] || count($filter['value_map']) > 20)) throw new InvalidArgumentException('Invalid catalog input value mapping');
			if(isset($filter['value_map']) && in_array($inputFields[$filter['field']]['type'], ['select', 'radio', 'checkbox'], true)) {
				$options = $inputFields[$filter['field']]['type'] === 'checkbox' ? ['0' => '', '1' => ''] : $inputFields[$filter['field']]['options'];
				foreach($filter['value_map'] as $key => $value) if(!array_key_exists((string)$key, $options)) throw new InvalidArgumentException('Unknown catalog input option');
			}
			$values = $filter['values'] ?? array_values($filter['value_map'] ?? []);
			if(!is_array($values) || (isset($filter['values']) && (!$values || array_values($values) !== $values || count($values) > 20 || ($filter['operator'] !== 'eq' && count($values) !== 1)))) throw new InvalidArgumentException('Invalid catalog value list');
			foreach($values as $value) {
				if(!is_scalar($value) || is_bool($value) || trim((string)$value) === '' || strlen((string)$value) > 255 || ($filter['type'] === 'number' && Shops_Service_InquirySelection::decimal($value) === null)) throw new InvalidArgumentException('Invalid catalog comparison value');
			}
		}
		unset($filter);
		return ['step' => $step, 'item_field' => $itemField, 'categories' => array_values(array_unique(array_map('intval', $categories))), 'include_subcategories' => $selection['include_subcategories'] ?? false, 'limit' => $limit, 'filters' => $filters];
	}

	private static function collectFields(array $fields, array &$result, array &$names, ?array $dependency = null): void
	{
		foreach($fields as $field) {
			if(!is_array($field) || !is_string($field['name'] ?? null) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $field['name'])
				|| !is_string($field['type'] ?? null) || !in_array($field['type'], ['text', 'number', 'email', 'textarea', 'select', 'radio', 'checkbox', 'hidden', 'tel', 'url', 'date', 'search'], true)
				|| in_array($field['name'], ['csrf_token', 'inquiry_token', 'step', 'back', 'next', '_settings', '_selection', '_quote'], true) || isset($names[$field['name']])) {
				throw new InvalidArgumentException('Invalid or duplicate field');
			}
			$names[$field['name']] = true;
			if($dependency !== null) {
				$field['depends_on'] = $dependency['name'];
				$field['depends_value'] = $dependency['value'];
			}
			if(isset($field['depends_on'])) {
				$values = $field['depends_value'] ?? null;
				if(!is_string($field['depends_on']) || (!is_scalar($values) && (!is_array($values) || !$values || array_values($values) !== $values))) throw new InvalidArgumentException('Invalid dependency');
				foreach((array)$values as $value) if(!is_scalar($value)) throw new InvalidArgumentException('Invalid dependency value');
			}
			if(isset($field['source']) && ($field['source'] !== 'country' || $field['type'] !== 'select')) throw new InvalidArgumentException('Unknown inquiry option source');
			$exclusiveMinimum = $field['attribs']['data-min-exclusive'] ?? null;
			if($exclusiveMinimum !== null && ($field['type'] !== 'number' || !is_numeric($exclusiveMinimum) || !is_finite((float)$exclusiveMinimum))) throw new InvalidArgumentException('Invalid exclusive minimum');
			if(in_array($field['type'], ['select', 'radio'], true)) {
				if(!is_array($field['options'] ?? null) || !$field['options']) throw new InvalidArgumentException('Missing selection options');
				foreach($field['options'] as $value => $label) {
					if(!is_string($label) && !is_numeric($label)) throw new InvalidArgumentException('Invalid selection option');
				}
			}
			$dependencies = $field['depends'] ?? [];
			unset($field['depends']);
			$result[] = $field;
			if(!is_array($dependencies)) throw new InvalidArgumentException('Invalid dependent fields');
			foreach($dependencies as $trigger => $children) {
				if(!is_array($children) || !$children) throw new InvalidArgumentException('Invalid dependent fields');
				self::collectFields($children, $result, $names, ['name' => $field['name'], 'value' => self::dependencyValue($field, $trigger)]);
			}
		}
	}

	public static function dependencyValue(array $field, $trigger): string
	{
		$trigger = (string)$trigger;
		if($field['type'] === 'checkbox' && in_array($trigger, ['0', '1'], true)) return $trigger;
		$options = $field['options'] ?? [];
		if(array_key_exists($trigger, $options)) return $trigger;
		$matches = array_keys($options, $trigger, true);
		if(count($matches) !== 1) throw new InvalidArgumentException('Unknown or ambiguous dependency value');
		return (string)$matches[0];
	}
}
