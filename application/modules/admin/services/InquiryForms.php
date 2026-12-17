<?php

// Text and field maintenance of a shop's inquiry forms. Saves are checked as a whole: title and introduction are plain text,
// the field JSON must keep its structure, the method contracts and the protected selection bindings. A text-only change
// keeps the stored field bytes, so old or broken definitions and their publication stay untouched.
class Admin_Service_InquiryForms
{
	public const MAX_BYTES = 65535;
	public const MAX_INPUT = 262144;
	private const FIELD_KEYS = ['name', 'type', 'label', 'description', 'info', 'unit', 'default', 'value', 'required', 'options', 'attribs', 'depends', 'depends_on', 'depends_value', 'format', 'col', 'tab', 'section', 'order', 'source'];
	private const TEXT_KEYS = ['label', 'description', 'info', 'unit', 'section', 'tab'];
	private const ATTRIBS = ['id', 'class', 'placeholder', 'readonly', 'disabled', 'min', 'max', 'step', 'pattern', 'minlength', 'maxlength', 'autocomplete', 'autofocus', 'multiple', 'size', 'rows', 'cols', 'accept', 'inputmode', 'spellcheck', 'title', 'checked', 'tabindex'];
	private const TYPES = ['text', 'number', 'email', 'textarea', 'select', 'radio', 'checkbox', 'hidden', 'tel', 'url', 'date', 'search'];
	private const RESERVED = ['csrf_token', 'inquiry_token', 'step', 'back', 'next', '_settings', '_selection', '_quote', '_fields'];
	// Contract messages of Shops_Model_FormConfig and Shops_Service_SelectionEquipment with a readable explanation.
	private const CONTRACTS = [
		'Invalid equipment step' => 'EQUIPMENT_STEP', 'Invalid equipment field' => 'EQUIPMENT_FIELD', 'Invalid equipment rule' => 'EQUIPMENT_RULE', 'Invalid equipment question' => 'EQUIPMENT_QUESTION',
		'Invalid BERGCOLD identity field' => 'ITEM_FIELD', 'Invalid BERGCOLD input field' => 'INPUT_FIELD', 'Invalid BERGCOLD selection step' => 'SELECTION_STEP',
		'Invalid fluid field' => 'FLUID', 'Invalid fluid values' => 'FLUID', 'Ambiguous fluid values' => 'FLUID', 'Invalid fluid settings' => 'FLUID', 'Invalid fluid concentration field' => 'FLUID',
		'Invalid hydraulic field' => 'HYDRAULICS', 'Invalid hydraulic settings' => 'HYDRAULICS', 'Invalid or cyclic field dependency' => 'DEPENDENCY', 'Unknown or ambiguous dependency value' => 'DEPENDENCY',
		'Invalid catalog item field' => 'ITEM_FIELD', 'Catalog selection needs a following form step' => 'SELECTION_STEP', 'Invalid variant selection steps' => 'SELECTION_STEP',
	];

	private Admin_Service_SelectionConfiguration $selection;

	public function __construct() { $this->selection = new Admin_Service_SelectionConfiguration(); }

	public function forms(int $siteId): array
	{
		$c = $this->selection->context($siteId);
		$forms = Zend_Db_Table::getDefaultAdapter()->fetchAll('SELECT id, title, language FROM shopinquiryform WHERE shopid = ? AND clientid = ? AND deleted = 0 ORDER BY id', [$siteId, $c['owner']]);
		return $c + ['forms' => $forms];
	}

	public function load(int $siteId, int $formId): array
	{
		$c = $this->selection->context($siteId);
		$row = $this->row($c, $formId);
		$errors = [];
		try { $this->check($row['fields'], null); } catch(Admin_Service_InquiryFormsException $e) { $errors = $e->errors; }
		try { $combinable = (bool)self::combineProposal($row['fields'], (string)$row['language']); } catch(Admin_Service_InquiryFormsException $e) { $combinable = false; }
		$template = $combinable && (json_decode($row['fields'])->_settings->selection->fluid ?? null) instanceof stdClass;
		try { $adjustable = !$combinable && self::proposal($row['fields'], (string)$row['language']); } catch(Admin_Service_InquiryFormsException $e) { $adjustable = false; }
		return $c + ['form' => $row, 'fields' => self::editorText($row['fields']), 'state' => self::state($row), 'errors' => $errors, 'url' => $this->publicUrl($c, $formId), 'combinable' => $combinable, 'template' => $template, 'adjustable' => $adjustable];
	}

	// Stores title, introduction and (when changed) fields if the form still has the loaded state. Returns the stored row.
	public function save(int $siteId, int $formId, array $input): array
	{
		if(array_diff(array_keys($input), ['title', 'description', 'fields', 'state']) || array_filter($input, static fn($value): bool => !is_string($value)) || count($input) !== 4) throw new InvalidArgumentException('INQUIRY_FORM_INPUT');
		$c = $this->selection->context($siteId);
		$errors = [];
		$title = trim(str_replace(["\r\n", "\r"], "\n", $input['title']));
		$description = trim(str_replace(["\r\n", "\r"], "\n", $input['description']));
		if($title === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title) > 255 || preg_match('/[\x00-\x1F\x7F]/u', $title)) $errors[] = ['ERROR_TITLE'];
		if(!mb_check_encoding($description, 'UTF-8') || mb_strlen($description) > 5000 || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/u', $description)) $errors[] = ['ERROR_DESCRIPTION'];
		if(preg_match('/[\x{10000}-\x{10FFFF}]/u', $title.$description)) $errors[] = ['ERROR_CHARACTERS'];
		if(strlen($input['fields']) > self::MAX_INPUT) $errors[] = ['ERROR_SIZE', number_format(strlen($input['fields']), 0, ',', '.')];
		if($errors) throw new Admin_Service_InquiryFormsException($errors);
		$db = Zend_Db_Table::getDefaultAdapter();
		$db->beginTransaction();
		try {
			$row = $this->row($c, $formId, true);
			if(!hash_equals(self::state($row), $input['state'])) throw new DomainException('INQUIRY_FORM_STALE', 409);
			$fields = $this->changed($row['fields'], $input['fields']) ? $this->check($input['fields'], $row['fields']) : $row['fields'];
			if($title !== $row['title'] || $description !== (string)$row['description'] || $fields !== $row['fields']) {
				$db->update('shopinquiryform', ['title' => $title, 'description' => $description, 'fields' => $fields, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $c['actor']], ['id = ?' => $formId, 'shopid = ?' => $siteId, 'clientid = ?' => $c['owner'], 'deleted = ?' => 0]);
			}
			$db->commit();
		} catch(Throwable $e) { $db->rollBack(); throw $e; }
		return $this->row($c, $formId);
	}

	// Validates a changed field definition against the stored one; returns the compact JSON to store.
	public function check(string $text, ?string $stored): string
	{
		if(!mb_check_encoding($text, 'UTF-8')) throw new Admin_Service_InquiryFormsException([['ERROR_ENCODING']]);
		$object = json_decode($text, false, 64);
		if(json_last_error() !== JSON_ERROR_NONE) throw new Admin_Service_InquiryFormsException([['ERROR_JSON', json_last_error_msg()]]);
		if(!$object instanceof stdClass) throw new Admin_Service_InquiryFormsException([['ERROR_ROOT']]);
		$compact = json_encode($object, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if($compact === false) throw new Admin_Service_InquiryFormsException([['ERROR_JSON', json_last_error_msg()]]);
		if(preg_match('/[\x{10000}-\x{10FFFF}]/u', $compact)) throw new Admin_Service_InquiryFormsException([['ERROR_CHARACTERS']]);
		if(strlen($compact) > self::MAX_BYTES) throw new Admin_Service_InquiryFormsException([['ERROR_SIZE', number_format(strlen($compact), 0, ',', '.')]]);
		$config = json_decode($compact, true);
		$errors = $this->structure($config);
		if(!$errors && $stored !== null) $errors = $this->protectedSettings($config, $stored);
		if(!$errors) {
			try { Shops_Model_FormConfig::normalize($config); }
			catch(InvalidArgumentException|DomainException $e) {
				$errors[] = isset(self::CONTRACTS[$e->getMessage()]) ? ['ERROR_'.self::CONTRACTS[$e->getMessage()], $this->contractField($config, self::CONTRACTS[$e->getMessage()])] : ['ERROR_CONTRACT', $e->getMessage()];
			}
		}
		if($errors) throw new Admin_Service_InquiryFormsException($errors);
		return $compact;
	}

	// Editable proposal of the editor text: model and equipment in one step where they are separate (combineProposal), otherwise
	// only the missing field settings of a cooling form with a heat transfer medium (adjust). Nothing is stored here.
	public static function proposal(string $text, string $language = ''): array
	{
		try { return self::combineProposal($text, $language); }
		catch(Admin_Service_InquiryFormsException $e) { if($e->errors !== [['PROPOSAL_NONE']]) throw $e; }
		$config = json_decode($text, false, 64);
		$settings = $config instanceof stdClass ? ($config->_settings->selection ?? null) : null;
		if(!$settings instanceof stdClass || !($settings->fluid ?? null) instanceof stdClass || !Items_Service_SelectionMethods::cooling((string)($settings->method ?? ''))) throw new Admin_Service_InquiryFormsException([['PROPOSAL_NONE']]);
		$changes = self::adjust($config, $language);
		if(!array_filter($changes, static fn(array $change): bool => $change[0] !== 'PROPOSAL_COLUMNS_KEPT')) throw new Admin_Service_InquiryFormsException([['PROPOSAL_NONE']]);
		return ['fields' => json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'changes' => $changes];
	}

	// Editable proposal that shows model and equipment in one step: the equipment field moves behind the model field, an
	// equipment step left empty is dropped (numbered steps behind it close the gap) and equipment.step names the model step.
	// Nothing else changes. Other fields shown with the models are listed for a decision; nothing is stored here.
	public static function combineProposal(string $text, string $language = ''): array
	{
		$config = json_decode($text, false, 64);
		$settings = $config instanceof stdClass ? ($config->_settings->selection ?? null) : null;
		$item = $settings->item_field ?? null; $equipment = $settings->equipment->field ?? null; $from = (string)($settings->equipment->step ?? '');
		if(!is_string($item) || !is_string($equipment) || empty($settings->publication_key) || !Items_Service_SelectionMethods::cooling((string)($settings->method ?? ''))) throw new Admin_Service_InquiryFormsException([['PROPOSAL_NONE']]);
		$order = array_values(array_diff(array_map('strval', array_keys((array)$config)), ['_settings']));
		$to = null;
		foreach($order as $step) foreach(is_array($config->$step) ? $config->$step : [] as $field) if(($field->name ?? null) === $item) $to = $step;
		$at = array_search($from, $order, true);
		if($to === null || $at === false || $at <= array_search($to, $order, true) || !is_array($config->$from)) throw new Admin_Service_InquiryFormsException([['PROPOSAL_NONE']]);
		$moved = array_values(array_filter($config->$from, static fn($field): bool => ($field->name ?? null) === $equipment));
		if(count($moved) !== 1) throw new Admin_Service_InquiryFormsException([['PROPOSAL_NONE']]);
		$changes = [['PROPOSAL_MOVED', $equipment, $from, $to, $item], ['PROPOSAL_SETTING', $from, $to]];
		$config->$from = array_values(array_filter($config->$from, static fn($field): bool => ($field->name ?? null) !== $equipment));
		$fields = [];
		foreach($config->$to as $field) { $fields[] = $field; if(($field->name ?? null) === $item) $fields[] = $moved[0]; }
		$config->$to = $fields;
		$settings->equipment->step = is_int($settings->equipment->step) ? (int)$to : $to;
		if(!$config->$from) {
			// Numbered steps keep counting without a gap; named steps keep their names.
			$names = array_values(array_diff($order, [$from]));
			$renamed = $order === array_map('strval', range(1, count($order))) ? array_map('strval', range(1, count($names))) : $names;
			$result = new stdClass();
			foreach(array_keys((array)$config) as $key) {
				$key = (string)$key;
				if($key === $from) continue;
				$name = $key === '_settings' ? $key : $renamed[array_search($key, $names, true)];
				$result->$name = $config->$key;
			}
			$changes[] = ['PROPOSAL_REMOVED', $from];
			foreach($names as $index => $key) if($renamed[$index] !== $key) $changes[] = ['PROPOSAL_RENAMED', $key, $renamed[$index]];
			$config = $result;
		}
		if(($settings->fluid ?? null) instanceof stdClass) $changes = array_merge($changes, self::template($config, $to), self::adjust($config, $language));
		$others = [];
		foreach($config->$to as $field) if(is_string($field->name ?? null) && !in_array($field->name, [$item, $equipment], true) && ($field->type ?? null) !== 'hidden') $others[] = $field->name;
		if($others) $changes[] = ['PROPOSAL_OTHERS', $to, implode(', ', $others)];
		return ['fields' => json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'changes' => $changes];
	}

	// Template for cooling forms with a heat transfer medium, derived only from the field roles under _settings.selection:
	// the operating data lead with the medium (its glycol details below it), then the three design inputs; preliminary
	// questions of the model step that only feed equipment hints go together with exactly these hints, because model and
	// equipment are now answered in the same step; a single free text moves to the last step before its consent checkboxes.
	// Fields that cannot be assigned unambiguously stay where they are and are listed for a decision.
	private static function template(stdClass $config, string $model): array
	{
		$settings = $config->_settings->selection; $fluid = $settings->fluid; $changes = [];
		$name = static fn($field): ?string => is_string($field->name ?? null) ? $field->name : null;
		$inputs = array_values(array_filter([$settings->capacity_field ?? null, $settings->water_field ?? null, $settings->ambient_field ?? null], 'is_string'));
		$medium = is_string($fluid->medium_field ?? null) ? $fluid->medium_field : null;
		$details = array_values(array_filter([$fluid->type_field ?? null, $fluid->concentration_field ?? null], 'is_string'));
		$roles = array_merge($inputs, [$medium], $details, array_filter([$fluid->basis_field ?? null, $settings->item_field ?? null, $settings->equipment->field ?? null], 'is_string'), array_values(array_filter((array)($settings->hydraulics ?? []), 'is_string')));
		$steps = array_values(array_diff(array_map('strval', array_keys((array)$config)), ['_settings']));
		$parents = [];
		$walk = function(array $fields) use (&$walk, &$parents) { foreach($fields as $field) { if(is_string($field->depends_on ?? null)) $parents[$field->depends_on] = true; foreach((array)($field->depends ?? []) as $children) if(is_array($children)) $walk($children); } };
		foreach($steps as $step) if(is_array($config->$step)) $walk($config->$step);

		// Operating data: only when medium and design inputs are top-level fields of the same step.
		foreach($steps as $step) {
			$fields = is_array($config->$step) ? $config->$step : [];
			$names = array_map($name, $fields);
			if($medium === null || count($inputs) !== 3 || !in_array($medium, $names, true) || array_diff($inputs, $names)) continue;
			$first = min(array_map(static fn($role) => array_search($role, $names, true), array_merge($inputs, [$medium])));
			$dependents = array_filter($fields, static fn($field): bool => ($field->depends_on ?? null) === $medium);
			$lead = array_slice($fields, 0, $first);
			$ordered = array_merge($lead, [$fields[array_search($medium, $names, true)]], array_values($dependents), array_map(static fn($role) => $fields[array_search($role, $names, true)], array_filter($names, static fn($n) => in_array($n, $inputs, true))));
			$ordered = array_merge($ordered, array_values(array_filter($fields, static fn($field): bool => !in_array($field, $ordered, true))));
			if($ordered !== $fields) { $config->$step = $ordered; $changes[] = ['PROPOSAL_ORDER', $step, implode(', ', array_map($name, $ordered))]; }
			// Columns: the medium beside a single leading question, glycol type and share side by side, three inputs in one row.
			$columns = [];
			$visibleLead = array_values(array_filter($lead, static fn($field): bool => ($field->type ?? null) !== 'hidden'));
			$mediumField = $fields[array_search($medium, $names, true)];
			if(count($visibleLead) === 1) array_push($columns, [$visibleLead[0], 6], [$mediumField, 6]);
			$found = [];
			$collect = function(array $list) use (&$collect, &$found, $details) { foreach($list as $field) { if(in_array($field->name ?? null, $details, true)) $found[$field->name] = $field; foreach((array)($field->depends ?? []) as $children) if(is_array($children)) $collect($children); } };
			$collect([$mediumField]); $collect(array_values($dependents));
			if(count($found) === 2) foreach($details as $detail) $columns[] = [$found[$detail], 6];
			foreach($ordered as $field) if(in_array($field->name ?? null, $inputs, true)) $columns[] = [$field, 4];
			$set = [];
			foreach($columns as [$field, $col]) if((string)($field->col ?? '') !== (string)$col) { $field->col = $col; $set[] = $field->name.' '.$col; }
			if($set) $changes[] = ['PROPOSAL_COLUMNS', $step, implode(', ', $set)];
			break;
		}

		// Preliminary questions of the model step that only feed equipment hints, together with exactly their hints.
		$hints = is_array($settings->equipment->hints ?? null) ? $settings->equipment->hints : [];
		$hinted = array_unique(array_filter(array_map(static fn($hint) => $hint->field ?? null, $hints), 'is_string'));
		$removed = [];
		foreach($config->$model as $field) {
			$fieldName = $name($field);
			if($fieldName !== null && in_array($fieldName, $hinted, true) && !in_array($fieldName, $roles, true) && !isset($field->depends) && !isset($field->depends_on) && !isset($parents[$fieldName])) $removed[] = $fieldName;
		}
		if($removed) {
			foreach($config->$model as $field) if(in_array($name($field), $removed, true)) $changes[] = [!empty($field->required) ? 'PROPOSAL_QUESTION_REQUIRED' : 'PROPOSAL_QUESTION', $field->name, (string)($field->label ?? $field->name), $model];
			foreach($hints as $hint) if(in_array($hint->field ?? null, $removed, true)) $changes[] = [!empty($hint->require) ? 'PROPOSAL_HINT_REQUIRED' : 'PROPOSAL_HINT_REMOVED', $hint->field, implode(', ', array_merge((array)($hint->groups ?? []), (array)($hint->components ?? [])))];
			$config->$model = array_values(array_filter($config->$model, static fn($field): bool => !in_array($field->name ?? null, $removed, true)));
			$settings->equipment->hints = array_values(array_filter($hints, static fn($hint): bool => !in_array($hint->field ?? null, $removed, true)));
		}

		// A single free text of the model step moves to the last step, before its trailing consent checkboxes.
		$steps = array_values(array_diff(array_map('strval', array_keys((array)$config)), ['_settings']));
		$last = end($steps);
		$texts = array_values(array_filter($config->$model, static fn($field): bool => ($field->type ?? null) === 'textarea' && !in_array($field->name ?? null, $roles, true) && !isset($field->depends) && !isset($field->depends_on) && !isset($parents[$field->name ?? ''])));
		if(count($texts) === 1 && $last !== $model && is_array($config->$last)) {
			$target = $config->$last; $at = count($target);
			while($at > 0 && ($target[$at - 1]->type ?? null) === 'checkbox') $at--;
			$before = $target[$at] ?? null;
			array_splice($target, $at, 0, $texts);
			$config->$last = $target;
			$config->$model = array_values(array_filter($config->$model, static fn($field): bool => $field !== $texts[0]));
			$changes[] = [$before === null ? 'PROPOSAL_TEXT_END' : 'PROPOSAL_TEXT', $texts[0]->name, (string)($texts[0]->label ?? $texts[0]->name), $model, $last, $before === null ? '' : (string)($before->name ?? '')];
		}
		return $changes;
	}

	// Missing field settings of a cooling form with a heat transfer medium, derived from the field roles: decimal input of the
	// design values and the glycol share, a neutral first glycol type, paired contact fields side by side and the optional
	// hydraulic details behind one checkbox (_settings.selection.hydraulics). Set values, own labels and unclear cases stay.
	private static function adjust(stdClass $config, string $language): array
	{
		$settings = $config->_settings->selection; $fluid = $settings->fluid; $changes = [];
		$translator = new DEEC_Translate($language); $translator->loadModule('admin');
		$t = static fn(string $key): string => $translator->t('INQUIRY_FORM_PROPOSAL_'.$key);
		$name = static fn($field): ?string => is_string($field->name ?? null) ? $field->name : null;
		$steps = array_values(array_diff(array_map('strval', array_keys((array)$config)), ['_settings']));
		$all = [];
		$walk = function(array $fields) use (&$walk, &$all, $name) { foreach($fields as $field) { if($field instanceof stdClass && $name($field) !== null) $all[$field->name] = $field; foreach((array)($field->depends ?? []) as $children) if(is_array($children)) $walk($children); } };
		foreach($steps as $step) if(is_array($config->$step)) $walk($config->$step);

		// Decimal input (e.g. 20.5 kW or 7.5 °C) where no step is set; limits and other attributes stay.
		$decimal = [];
		foreach([$settings->capacity_field ?? null, $settings->water_field ?? null, $settings->ambient_field ?? null, $fluid->concentration_field ?? null] as $role) {
			$field = is_string($role) ? ($all[$role] ?? null) : null;
			if(!$field || ($field->type ?? null) !== 'number' || isset($field->attribs->step)) continue;
			if(isset($field->attribs) && !$field->attribs instanceof stdClass && $field->attribs !== []) continue;
			if(!isset($field->attribs) || $field->attribs === []) $field->attribs = new stdClass();
			$field->attribs->step = 'any'; $decimal[] = $role;
		}
		if($decimal) $changes[] = ['PROPOSAL_DECIMAL', implode(', ', $decimal)];

		// A neutral first glycol type: without a chosen type no glycol is assumed (an existing empty choice moves first).
		$type = is_string($fluid->type_field ?? null) ? ($all[$fluid->type_field] ?? null) : null;
		if($type && ($type->type ?? null) === 'select' && (is_array($type->options ?? null) || ($type->options ?? null) instanceof stdClass)) {
			$options = (array)$type->options;
			if((string)array_key_first($options) !== '' || (string)($type->default ?? '') !== '') {
				$neutral = (string)($options[''] ?? $t('CHOOSE')); unset($options['']);
				$type->options = (object)(['' => $neutral] + $options);
				$default = (string)($type->default ?? ''); unset($type->default);
				$changes[] = [$default === '' ? 'PROPOSAL_CHOICE' : 'PROPOSAL_CHOICE_DEFAULT', $type->name, $neutral, $default];
			}
		}

		// Contact pairs of the last step side by side (postcode and city 4 + 8), only when each role is one short field and
		// both follow each other at full width; otherwise the widths stay and are named.
		$last = end($steps);
		if(is_array($config->$last)) {
			$fields = $config->$last; $names = array_map(static fn($field): string => strtolower((string)($field->name ?? '')), $fields);
			$width = static fn($field): int => isset($field->col) ? (int)$field->col : 12;
			$set = $kept = [];
			foreach([['company', 'person', 6, 6], ['firstname', 'lastname', 6, 6], ['email', 'phone', 6, 6], ['postcode', 'city', 4, 8]] as [$left, $right, $a, $b]) {
				$at = array_keys(array_intersect($names, Contacts_Service_InquiryWorkflow::CONTACT_FIELDS[$left]));
				$bt = array_keys(array_intersect($names, Contacts_Service_InquiryWorkflow::CONTACT_FIELDS[$right]));
				if(!$at || !$bt) continue;
				$pair = count($at) === 1 && count($bt) === 1 && $bt[0] === $at[0] + 1 ? [$fields[$at[0]], $fields[$bt[0]]] : [];
				$plain = static fn($field): bool => in_array($field->type ?? null, ['text', 'email', 'tel', 'number'], true) && !isset($field->depends) && !isset($field->depends_on);
				if($pair && $plain($pair[0]) && $plain($pair[1]) && $width($pair[0]) === 12 && $width($pair[1]) === 12) {
					$pair[0]->col = $a; $pair[1]->col = $b; array_push($set, $pair[0]->name.' '.$a, $pair[1]->name.' '.$b);
				} elseif(!$pair || $width($pair[0]) === 12 || $width($pair[1]) === 12) {
					foreach(array_merge($at, $bt) as $index) if($name($fields[$index]) !== null) $kept[] = $fields[$index]->name.' '.(isset($fields[$index]->col) ? $fields[$index]->col : '12');
				}
			}
			if($set) $changes[] = ['PROPOSAL_COLUMNS', $last, implode(', ', $set)];
			if($kept) $changes[] = ['PROPOSAL_COLUMNS_KEPT', $last, implode(', ', array_unique($kept))];
		}

		// Optional hydraulic details at the end of the operating data: missing ones behind the checkbox of the existing ones,
		// otherwise behind a new checkbox. Mapped fields elsewhere (e.g. inside a dependency) stay for a decision.
		$roles = ['spread_field' => ['spreizung', 'SPREAD', 'K', ['min' => '1', 'max' => '20']], 'return_field' => ['ruecklauf', 'RETURN', '°C', []],
			'flow_field' => ['volumenstrom', 'FLOW', 'm³/h', ['min' => '0']], 'pressure_field' => ['differenzdruck', 'PRESSURE', 'bar', ['min' => '0']]];
		$step = (string)($settings->step ?? ''); $mapping = $settings->hydraulics ?? null;
		$mapped = $mapping instanceof stdClass ? array_filter((array)$mapping, 'is_string') : [];
		if(($mapping === null || $mapping instanceof stdClass) && ($missing = array_diff_key($roles, $mapped)) && is_array($config->$step ?? null)) {
			$top = $config->$step; $topNames = array_map($name, $top);
			$found = array_filter(array_map(static fn(string $field) => array_search($field, $topNames, true), $mapped), static fn($index): bool => $index !== false);
			if(count($found) !== count($mapped)) $changes[] = ['PROPOSAL_HYDRAULICS_KEPT', $step];
			else {
				$unique = function(string $base) use (&$all): string { $candidate = $base; for($n = 2; isset($all[$candidate]); $n++) $candidate = $base.'_'.$n; $all[$candidate] = true; return $candidate; };
				if($found) {
					$first = $top[min($found)]; $at = max($found) + 1;
					$parent = isset($first->depends_on) ? ['depends_on' => $first->depends_on, 'depends_value' => $first->depends_value ?? '1'] : [];
					$col = isset($first->col) ? ['col' => $first->col] : [];
				} else {
					$checkbox = $unique('erweitert'); $at = count($top) + 1;
					$top[] = (object)['name' => $checkbox, 'type' => 'checkbox', 'label' => $t('FIELD_ADVANCED')];
					$parent = ['depends_on' => $checkbox, 'depends_value' => '1']; $col = ['col' => 6];
				}
				$added = $new = [];
				foreach($missing as $key => [$base, $label, $unit, $limits]) {
					$field = $unique($base); $added[] = $field; $mapped[$key] = $field;
					$new[] = (object)(['name' => $field, 'type' => 'number', 'label' => $t('FIELD_'.$label), 'description' => $t('FIELD_'.$label.'_HELP'), 'unit' => $unit] + $parent + $col + ['attribs' => (object)(['step' => 'any'] + $limits)]);
				}
				array_splice($top, $at, 0, $new);
				$config->$step = $top;
				$settings->hydraulics = (object)$mapped;
				$changes[] = $parent ? ['PROPOSAL_HYDRAULICS', $step, implode(', ', $added), $parent['depends_on']] : ['PROPOSAL_HYDRAULICS_VISIBLE', $step, implode(', ', $added)];
			}
		}
		return $changes;
	}

	public static function state(array $row): string
	{
		return hash('sha256', implode("\0", array_map(static fn($value): string => strlen((string)$value).':'.$value, [$row['title'], $row['description'], $row['fields']])));
	}

	// Readable editor text; a broken definition is shown exactly as stored.
	public static function editorText(string $fields): string
	{
		$object = json_decode($fields, false, 64);
		if(json_last_error() !== JSON_ERROR_NONE || !$object instanceof stdClass) return $fields;
		return json_encode($object, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $fields;
	}

	// Browsers submit textarea line breaks as CRLF: an unchanged (also broken) definition keeps its stored bytes.
	private function changed(string $stored, string $text): bool
	{
		$lines = static fn(string $value): string => str_replace(["\r\n", "\r"], "\n", $value);
		if(in_array($lines($text), [$lines($stored), $lines(self::editorText($stored))], true)) return false;
		$old = json_decode($stored, true, 64); $new = json_decode($text, true, 64);
		return json_last_error() !== JSON_ERROR_NONE || $old === null || $old !== $new;
	}

	private function row(array $c, int $formId, bool $lock = false): array
	{
		$row = Zend_Db_Table::getDefaultAdapter()->fetchRow('SELECT id, shopid, clientid, title, description, language, fields, modified, modifiedby FROM shopinquiryform WHERE id = ? AND shopid = ? AND clientid = ? AND deleted = 0'.($lock ? ' FOR UPDATE' : ''), [$formId, $c['site']['id'], $c['owner']]);
		if(!$row) throw new DomainException('INQUIRY_FORM_NOT_FOUND', 404);
		$row['title'] = (string)$row['title']; $row['description'] = (string)$row['description']; $row['fields'] = (string)$row['fields'];
		return $row;
	}

	// The public address of the stored form when the site publishes it under exactly one inquiry slug.
	private function publicUrl(array $c, int $formId): string
	{
		$site = $c['site'];
		$url = trim((string)($site['url'] ?? ''));
		if($url !== '' && !preg_match('~^https?://~i', $url)) $url = 'https://'.ltrim($url, '/');
		if(empty($site['activated']) || empty($site['inquiryenabled']) || !filter_var($url, FILTER_VALIDATE_URL)) return '';
		$slugs = (int)Zend_Db_Table::getDefaultAdapter()->fetchOne("SELECT COUNT(*) FROM slug WHERE module = 'shops' AND controller = 'inquiry' AND entityid = ? AND shopid = ? AND clientid = ? AND deleted = 0", [$formId, $site['id'], $c['owner']]);
		$path = $slugs === 1 ? (new Admin_Model_DbTable_Slug())->getPath('shops', 'inquiry', (int)$site['id'], $formId) : null;
		return $path === null ? '' : rtrim($url, '/').'/'.ltrim($path, '/');
	}

	// Structural checks with step and field names, including fields hidden behind dependencies.
	private function structure($config): array
	{
		$errors = []; $names = []; $steps = 0;
		foreach($config as $step => $fields) {
			$step = (string)$step;
			if($step === '_settings') { if(!is_array($fields) || ($fields && array_is_list($fields))) $errors[] = ['ERROR_SETTINGS']; continue; }
			$steps++;
			if(!is_array($fields) || !$fields || !array_is_list($fields)) { $errors[] = ['ERROR_STEP', $step]; continue; }
			$this->fields($fields, $step, $names, $errors, []);
		}
		if(!$steps) $errors[] = ['ERROR_NO_STEPS'];
		$equipment = $config['_settings']['selection']['equipment'] ?? null;
		if(!$errors && is_array($equipment)) {
			$order = array_values(array_diff(array_map('strval', array_keys($config)), ['_settings']));
			$position = array_search((string)($equipment['step'] ?? ''), $order, true);
			foreach(is_array($equipment['hints'] ?? null) ? $equipment['hints'] : [] as $index => $hint) {
				$field = is_array($hint) && is_string($hint['field'] ?? null) ? $hint['field'] : '';
				if(!isset($names[$field]) || ($position !== false && array_search($names[$field], $order, true) > $position)) $errors[] = ['ERROR_HINT', (int)$index + 1, $field];
			}
		}
		return array_slice($errors, 0, 30);
	}

	private function fields(array $fields, string $step, array &$names, array &$errors, array $parents): void
	{
		$local = [];
		foreach($fields as $index => $field) {
			if(!is_array($field) || !is_string($field['name'] ?? null) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $field['name']) || strlen($field['name']) > 64) { $errors[] = ['ERROR_FIELD_NAME', $step, $index + 1]; continue; }
			$name = $field['name'];
			if(in_array($name, self::RESERVED, true)) { $errors[] = ['ERROR_FIELD_RESERVED', $step, $name]; continue; }
			if(isset($names[$name])) $errors[] = ['ERROR_FIELD_DUPLICATE', $name, $names[$name], $step];
			$names[$name] ??= $step; $local[$name] = $field;
			if(!in_array($field['type'] ?? null, self::TYPES, true)) $errors[] = ['ERROR_FIELD_TYPE', $step, $name, is_scalar($field['type'] ?? null) ? (string)$field['type'] : ''];
			foreach(array_diff(array_keys($field), self::FIELD_KEYS) as $key) $errors[] = ['ERROR_FIELD_KEY', $step, $name, (string)$key];
			// Only a checkbox label may hold one checked link (see Shops_Form_DynamicForm::labelLink()), e.g. to the privacy policy.
			foreach(self::TEXT_KEYS as $key) if(isset($field[$key]) && (!is_string($field[$key]) || mb_strlen($field[$key]) > 1000
				|| (self::html($field[$key]) && !($key === 'label' && ($field['type'] ?? null) === 'checkbox' && Shops_Form_DynamicForm::labelLink($field[$key]) !== null)))) $errors[] = ['ERROR_FIELD_TEXT', $step, $name, $key];
			if(isset($field['col']) && ((!is_int($field['col']) && !(is_string($field['col']) && ctype_digit($field['col']))) || (int)$field['col'] < 1 || (int)$field['col'] > 12)) $errors[] = ['ERROR_FIELD_COL', $step, $name];
			if(isset($field['required']) && !in_array($field['required'], [true, false, 0, 1, '0', '1'], true)) $errors[] = ['ERROR_FIELD_FLAG', $step, $name, 'required'];
			if(isset($field['attribs'])) {
				if(!is_array($field['attribs']) || ($field['attribs'] && array_is_list($field['attribs']))) $errors[] = ['ERROR_FIELD_ATTRIB', $step, $name, 'attribs'];
				else foreach($field['attribs'] as $key => $value) {
					$key = (string)$key;
					if((!in_array($key, self::ATTRIBS, true) && !preg_match('/^(data|aria)-[a-z0-9-]+$/D', $key)) || (!is_scalar($value) && $value !== null) || self::html((string)$value) || stripos((string)$value, 'javascript:') !== false) $errors[] = ['ERROR_FIELD_ATTRIB', $step, $name, $key];
				}
			}
			if(in_array($field['type'] ?? null, ['select', 'radio'], true) && (!is_array($field['options'] ?? null) || !$field['options'] || array_filter($field['options'], static fn($label): bool => (!is_string($label) && !is_int($label) && !is_float($label)) || self::html((string)$label)))) $errors[] = ['ERROR_FIELD_OPTIONS', $step, $name];
			if(isset($field['depends'])) {
				if(!is_array($field['depends'])) { $errors[] = ['ERROR_FIELD_DEPENDS', $step, $name, '']; continue; }
				foreach($field['depends'] as $trigger => $children) {
					try { $valid = is_array($children) && $children && array_is_list($children) && Shops_Model_FormConfig::dependencyValue($field, $trigger) !== null; }
					catch(InvalidArgumentException $e) { $valid = false; }
					if(!$valid) { $errors[] = ['ERROR_FIELD_DEPENDS', $step, $name, (string)$trigger]; continue; }
					$this->fields($children, $step, $names, $errors, array_merge($parents, [$name]));
				}
			}
		}
		foreach($local as $name => $field) if(isset($field['depends_on']) && (!is_string($field['depends_on']) || ($names[$field['depends_on']] ?? null) !== $step)) $errors[] = ['ERROR_FIELD_PARENT', $step, $name, is_string($field['depends_on']) ? $field['depends_on'] : ''];
	}

	// System bindings and rules under _settings stay as stored; presentation (explanations), the equipment step, its hints and
	// follow-up questions and the hydraulic field mapping (checked by Shops_Model_FormConfig::bergcoldSettings) may change.
	private function protectedSettings(array $config, string $stored): array
	{
		$old = json_decode($stored, true, 64);
		$new = is_array($config['_settings'] ?? null) ? $config['_settings'] : [];
		if(!is_array($old)) {
			// Without a readable stored definition no binding can be proven: only unbound mappings may be repaired here.
			$bound = array_intersect_key(is_array($new['selection'] ?? null) ? $new['selection'] : [], array_flip(['storage', 'configuration_key', 'configuration_revision', 'configuration_sha256', 'configuration_formid', 'catalog_key', 'catalog_revision', 'catalog_sha256', 'publication_key']));
			return $bound ? [['ERROR_LOCKED', 'selection.'.array_key_first($bound)]] : [];
		}
		$path = self::difference(self::editable(is_array($old['_settings'] ?? null) ? $old['_settings'] : []), self::editable($new), '');
		return $path === null ? [] : [['ERROR_LOCKED', $path]];
	}

	// Presentation and the checked mapping of the optional hydraulic fields of a cooling selection may change.
	private static function editable(array $settings): array
	{
		if(is_array($settings['selection'] ?? null)) {
			unset($settings['selection']['explanations']);
			if(Items_Service_SelectionMethods::cooling((string)($settings['selection']['method'] ?? ''))) unset($settings['selection']['hydraulics']);
			if(is_array($settings['selection']['equipment'] ?? null)) unset($settings['selection']['equipment']['step'], $settings['selection']['equipment']['hints'], $settings['selection']['equipment']['questions']);
		}
		return $settings;
	}

	private static function difference($old, $new, string $path): ?string
	{
		if(!is_array($old) || !is_array($new)) return $old === $new ? null : ($path ?: '_settings');
		foreach(array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
			if(!array_key_exists($key, $old) || !array_key_exists($key, $new)) return ltrim($path.'.'.$key, '.');
			if(($found = self::difference($old[$key], $new[$key], ltrim($path.'.'.$key, '.'))) !== null) return $found;
		}
		return array_keys($old) === array_keys($new) ? null : ($path ?: '_settings');
	}

	private function contractField(array $config, string $contract): string
	{
		$selection = $config['_settings']['selection'] ?? [];
		return (string)match($contract) {
			'EQUIPMENT_STEP', 'EQUIPMENT_RULE', 'EQUIPMENT_QUESTION' => $selection['equipment']['step'] ?? '',
			'EQUIPMENT_FIELD' => $selection['equipment']['field'] ?? '',
			'ITEM_FIELD' => $selection['item_field'] ?? '',
			'SELECTION_STEP' => $selection['step'] ?? '',
			default => '',
		};
	}

	private static function html(string $text): bool { return (bool)preg_match('/<\s*[a-zA-Z\/!?]/', $text); }
}

class Admin_Service_InquiryFormsException extends InvalidArgumentException
{
	public array $errors;

	public function __construct(array $errors)
	{
		parent::__construct('INQUIRY_FORM_INVALID');
		$this->errors = $errors;
	}
}
