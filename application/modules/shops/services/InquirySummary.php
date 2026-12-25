<?php

// Readable summary of a stored inquiry, built only from persisted, server-validated data.
class Shops_Service_InquirySummary
{
	private const CONTACT_FIELDS = ['firma', 'company', 'name1', 'name', 'ansprechpartner', 'contactperson', 'firstname', 'vorname', 'lastname', 'nachname', 'email', 'e-mail', 'mail', 'phone', 'telefon', 'telephone', 'mobile', 'mobil', 'street', 'strasse', 'straße', 'adresse', 'address', 'postcode', 'plz', 'zip', 'city', 'stadt', 'ort', 'country', 'land', 'message', 'nachricht'];
	private const HIDDEN_FIELDS = ['origin', 'source_path', 'privacy', 'fax_number', 'subject', 'message', 'csrf_token', 'inquiry_token', 'step', 'next', 'back', 'purpose'];
	private const MACHINE_FIELDS = ['sku', 'item_sku', 'artikelnummer', 'titel'];

	private string $locale;
	private Closure $translate;

	public function __construct(string $locale = 'de_DE', ?callable $translate = null)
	{
		$this->locale = DEEC_Translate::normalizeLocale($locale);
		$translator = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
		$this->translate = Closure::fromCallable($translate ?? static fn(string $key, array $args = []): string => $translator instanceof DEEC_Translate ? $translator->t($key, $args) : ($args ? vsprintf($key, $args) : $key));
	}

	public function build(array $config, array $data, ?array $row = null, bool $internal = false): array
	{
		$definitions = [];
		foreach($config as $step => $fields) if($step !== '_settings' && is_array($fields)) self::collect($fields, $definitions);
		$settings = is_array($config['_settings']['selection'] ?? null) ? $config['_settings']['selection'] : [];
		$selection = is_array($data['_selection'] ?? null) ? $data['_selection'] : [];
		$cooling = Items_Service_SelectionMethods::cooling($selection['method'] ?? $settings['method'] ?? '');
		$machine = $cooling ? $this->machine($data, $row) : null;
		$requirements = $contact = $answers = [];
		// Answers to follow-up questions of the chosen equipment are shown with it (fields documented with the evidence).
		$asked = array_flip(array_merge([], ...array_column((array)($machine['equipment']['checks'] ?? []), 'answered')));
		foreach($data as $name => $value) {
			$name = (string)$name;
			$definition = is_array($data['_fields'][$name] ?? null) ? $data['_fields'][$name] : ($definitions[$name] ?? []);
			if($name === '' || $name[0] === '_' || in_array($name, self::HIDDEN_FIELDS, true) || ($definition['type'] ?? '') === 'hidden' || $name === ($settings['item_field'] ?? null)) continue;
			if($machine !== null && in_array($name, self::MACHINE_FIELDS, true)) continue;
			$text = $this->value($value, $definition);
			if($text === '') continue;
			$entry = ['label' => $this->t((string)($definition['label'] ?? '') ?: ucfirst(str_replace(['_', '-'], ' ', $name))), 'value' => $text];
			if(isset($asked[$name])) $answers[] = $entry + ['key' => 'answer'];
			elseif(in_array(strtolower($name), self::CONTACT_FIELDS, true) || in_array($definition['type'] ?? '', ['email', 'tel'], true)) $contact[] = $entry;
			else $requirements[] = $entry;
		}
		$message = trim((string)($data['message'] ?? $data['nachricht'] ?? ''));
		if($message !== '' && $message !== 'Dies ist eine automatisch generierte Anfrage.') $contact[] = ['label' => $this->t('INQUIRY_SUMMARY_MESSAGE'), 'value' => $message];

		$sections = [];
		if(isset($row['id'])) {
			$reference = [['label' => $this->t('INQUIRY_SUMMARY_REFERENCE'), 'value' => '#'.(int)$row['id']]];
			$created = strtotime((string)($row['created'] ?? ''));
			if($created) $reference[] = ['label' => $this->t('INQUIRY_SUMMARY_DATE'), 'value' => date($this->locale === 'de_DE' ? 'd.m.Y H:i' : 'Y-m-d H:i', $created)];
			$sections[] = ['key' => 'inquiry', 'title' => $this->t('INQUIRY_SUMMARY_INQUIRY'), 'rows' => $reference];
		}
		if($requirements) $sections[] = ['key' => 'requirements', 'title' => $this->t($cooling ? 'INQUIRY_SUMMARY_REQUIREMENTS' : 'INQUIRY_SUMMARY_DETAILS'), 'rows' => $requirements];
		$notes = [];
		if($machine !== null && isset($machine['error'])) $notes[] = $this->t('INQUIRY_SUMMARY_EVIDENCE_INVALID');
		elseif($machine !== null) {
			$sections[] = ['key' => 'selected', 'title' => $this->t('INQUIRY_SUMMARY_SELECTED'), 'rows' => $this->machineRows($machine, $internal)];
			if(is_array($machine['equipment'])) {
				$sections[] = ['key' => 'equipment', 'title' => $this->t('INQUIRY_SUMMARY_EQUIPMENT'), 'rows' => $this->equipmentRows($machine['equipment'], $internal, $machine['evidence']['hydraulics'] ?? null)];
				if(!empty($machine['equipment']['checks'])) $sections[] = ['key' => 'checks', 'title' => $this->t('INQUIRY_SUMMARY_CHECKS'), 'rows' => array_merge($this->checkRows($machine['equipment']['checks'], $machine['evidence'], $internal), $answers)];
				if($machine['equipment']['reviews']) $notes[] = $this->t('INQUIRY_SUMMARY_NOTE_EQUIPMENT');
			}
			if($internal) $sections[] = ['key' => 'technical', 'title' => $this->t('INQUIRY_SUMMARY_TECHNICAL'), 'rows' => $this->technicalRows($machine)];
			$notes[] = $this->t('INQUIRY_SUMMARY_NOTE_PRELIMINARY');
		} elseif($cooling) $notes[] = $this->t('INQUIRY_SUMMARY_NOTE_MANUAL');
		if($contact) $sections[] = ['key' => 'contact', 'title' => $this->t('INQUIRY_SUMMARY_CONTACT'), 'rows' => $contact];

		return ['subject' => $cooling ? $this->subject($selection, $settings, $data, $machine) : null, 'name' => $this->name($data), 'sections' => $sections, 'notes' => $notes, 'machine' => $machine && !isset($machine['error']) ? $machine : null];
	}

	// Verified selection evidence of an inquiry row, shared by the summary and the internal comparison.
	public static function evidence(array $data, array $row): ?array
	{
		$public = !isset($data['_selection']['bergcold']) && isset($data['_selection']['bergcold_public']);
		$record = $data['_selection']['bergcold'] ?? $data['_selection']['bergcold_public'] ?? null;
		if($record === null) return null;
		if(!is_array($record) || strlen(Items_Service_BergcoldSelection::encode($record)) > Items_Service_BergcoldSelection::MAX_EVIDENCE_BYTES + 4096 || !is_string($record['sha256'] ?? null)) throw new RuntimeException('BERGCOLD evidence integrity failure', 409);
		$hash = $record['sha256']; unset($record['sha256']);
		if(!hash_equals($hash, Items_Service_BergcoldSelection::digest($record))) throw new RuntimeException('BERGCOLD evidence integrity failure', 409);
		foreach(['clientid' => 'clientid', 'shopid' => 'shopid', 'formid' => 'formid'] as $key => $column) if(($record[$key] ?? null) !== (int)($row[$column] ?? 0)) throw new RuntimeException('BERGCOLD evidence binding failure', 409);
		if($public ? !hash_equals($record['token_sha256'] ?? '', hash('sha256', (string)($row['token'] ?? ''))) : ($record['inquiryid'] ?? null) !== (int)($row['id'] ?? 0)) throw new RuntimeException('BERGCOLD evidence binding failure', 409);
		return $record + ['sha256' => $hash, 'public' => $public];
	}

	private function machine(array $data, ?array $row): ?array
	{
		$record = $data['_selection']['bergcold'] ?? $data['_selection']['bergcold_public'] ?? null;
		if(!is_array($record)) return null;
		if($row !== null) {
			try { $record = self::evidence($data, $row); }
			catch(RuntimeException $e) { return ['error' => $e->getMessage()]; }
		}
		$evidence = $record['evidence'] ?? null;
		if(!is_array($evidence) || !is_array($evidence['machine'] ?? null)) return ['error' => 'BERGCOLD evidence incomplete'];
		$selected = is_array($data['_selection']['selected'] ?? null) ? $data['_selection']['selected'] : [];
		return [
			'itemid' => (int)($selected['itemid'] ?? $evidence['machine']['id'] ?? 0),
			'sku' => (string)($selected['sku'] ?? $evidence['machine']['sku'] ?? ''),
			'title' => (string)($selected['title'] ?? $evidence['machine']['title'] ?? ''),
			'evidence' => $evidence,
			'publication' => $record['publication'] ?? null,
			'saved_at' => $record['saved_at'] ?? null,
			'public' => isset($data['_selection']['bergcold_public']) && !isset($data['_selection']['bergcold']),
			// Documented equipment choice of a public selection (absent in older evidence).
			'equipment' => is_array($record['equipment'] ?? null) ? $record['equipment'] : null,
		];
	}

	// Chosen equipment as documented with the inquiry: standard equipment, chosen options with their shown price or state,
	// groups left to the supplier and the known total. Unselected options, identifiers and rules are not shown.
	private function equipmentRows(array $equipment, bool $internal, ?array $hydraulics = null): array
	{
		// Chosen pump options with the design target of their pressure class (as calculated with the selection).
		$pumps = [];
		foreach(($hydraulics['status'] ?? null) === 'calculated' ? ($hydraulics['pumps']['classes'] ?? []) : [] as $class) foreach($class['options'] as $pump) $pumps[$pump['option_code']] = $class['available_pressure_bar'];
		$money = fn($amount, $currency): string => $this->number($amount, 2).' '.(string)$currency;
		$rows = [];
		if($equipment['included']) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_EQUIPMENT_STANDARD'), 'value' => implode(', ', array_column($equipment['included'], 'title')).($equipment['included_complete'] ? '' : ', …')];
		$titles = array_column($equipment['selected'], 'title', 'key');
		// Pump variant: the maintained technical reference, else the option code (options without reference).
		$pump = static fn(array $entry): ?float => $pumps[!isset($entry['technical']) ? $entry['code'] : ($entry['technical']['kind'] === 'hydraulic_pump' ? ($entry['technical']['variant'] ?? $entry['code']) : '')] ?? null;
		// Package contents are named once under their package, with the design target of a contained pump and the standard
		// equipment they replace.
		$contents = $replaced = [];
		foreach($equipment['selected'] as $entry) if($entry['status'] === 'package' && isset($titles[$entry['package']])) {
			$contents[$entry['package']][] = $entry['title'].(($design = $pump($entry)) !== null ? ' ('.$this->t('INQUIRY_SUMMARY_PUMP_DESIGN', [$this->number($design, 1)]).')' : '');
			$replaced[$entry['package']] = array_merge($replaced[$entry['package']] ?? [], $entry['replaces'] ?? []);
		}
		foreach($equipment['selected'] as $entry) {
			if($entry['status'] === 'package' && isset($titles[$entry['package']])) continue;
			$name = $entry['title'].($entry['code'] !== '' && $entry['code'] !== $entry['title'] ? ' ('.$entry['code'].')' : '');
			$state = match($entry['status']) {
				'package' => $this->t('INQUIRY_SUMMARY_EQUIPMENT_PACKAGE', [$titles[$entry['package']] ?? '']),
				'on_request' => $this->t('INQUIRY_SUMMARY_PRICE_ON_REQUEST'),
				default => $entry['price'] !== null ? '+ '.$this->line($entry, fn($amount): string => $money($amount, $entry['currency'])) : '',
			};
			if($internal && isset($entry['review'])) $state = trim($state.' · '.$this->t('INQUIRY_SUMMARY_EQUIPMENT_REVIEW_'.strtoupper($entry['review'])), ' ·');
			if(($design = $pump($entry)) !== null) $state = trim($state.' · '.$this->t('INQUIRY_SUMMARY_PUMP_DESIGN', [$this->number($design, 1)]), ' ·');
			if(isset($entry['delivery'])) $state = trim($state.' · '.$this->t('INQUIRY_SUMMARY_EQUIPMENT_DELIVERY_'.strtoupper($entry['delivery'])), ' ·');
			if(!empty($contents[$entry['key']])) $state = trim($state.' · '.$this->t('INQUIRY_SUMMARY_EQUIPMENT_CONTAINS', [implode(', ', $contents[$entry['key']])]), ' ·');
			$replaces = array_values(array_unique(array_merge($entry['replaces'] ?? [], $replaced[$entry['key']] ?? [])));
			if($replaces) $state = trim($state.' · '.$this->t('INQUIRY_SUMMARY_EQUIPMENT_REPLACES', [implode(', ', $replaces)]), ' ·');
			// Supply data of a delivery; a medium delivery that does not match the design medium is a separate wish, never the
			// circuit filling, one of the right type names the state of its concentration.
			if(isset($entry['supply'])) $state = trim($state.' · '.$this->supply($entry['supply'], (int)($entry['quantity'] ?? 1)), ' ·');
			if(isset($entry['fluid']) && !$entry['fluid']['match']) $state = trim($state.' · '.$this->t('INQUIRY_SUMMARY_EQUIPMENT_FLUID_DEVIATES', [$this->medium($entry['fluid']['variant']), $this->medium($entry['fluid']['design'])]), ' ·');
			elseif(isset($entry['fluid']['concentration'])) $state = trim($state.' · '.$this->fluid($entry['fluid']), ' ·');
			$rows[] = ['label' => $entry['group'], 'value' => $name.($state !== '' ? ' – '.$state : '')];
		}
		foreach($equipment['supplier'] as $group) $rows[] = ['label' => $group['group'], 'value' => $this->t('INQUIRY_SUMMARY_EQUIPMENT_SUPPLIER')];
		// Requested or required equipment without a choice: named for the offer, never priced or added here.
		$or = ' '.$this->t('INQUIRY_SUMMARY_EQUIPMENT_OR').' ';
		// A supplier choice does not meet a requirement; it is named as left to the supplier.
		foreach($equipment['requirements'] ?? [] as $open) {
			$supplier = ($open['status'] ?? 'open') === 'supplier' ? '_SUPPLIER' : '';
			$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_EQUIPMENT_OPEN'), 'value' => $open['type'] === 'answer'
				? $this->t('INQUIRY_SUMMARY_EQUIPMENT_OPEN_ANSWER'.$supplier, [$open['label'], $open['value'], implode(', ', $open['groups'])])
				: $this->t('INQUIRY_SUMMARY_EQUIPMENT_OPEN_OPTION'.$supplier, [$open['option'], implode($or, $open['requires'])])];
		}
		if(!$equipment['selected'] && !$equipment['supplier']) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_EQUIPMENT_OPTIONS'), 'value' => $this->t('INQUIRY_SUMMARY_EQUIPMENT_NONE')];
		if(is_array($equipment['totals'])) $rows[] = ['key' => 'total', 'label' => $this->t($equipment['totals']['complete'] ? 'INQUIRY_SUMMARY_EQUIPMENT_TOTAL' : 'INQUIRY_SUMMARY_EQUIPMENT_SUBTOTAL'),
			'value' => $equipment['totals']['known'] === null ? $this->t('INQUIRY_SUMMARY_PRICE_ON_REQUEST') : $money($equipment['totals']['known'], $equipment['totals']['currency'])];
		return $rows;
	}

	// Follow-up points of the chosen equipment: the version hint (performance applies to the calculated base unit), each feature
	// with the options that bring it and its questions left open; internally also what sales checks.
	private function checkRows(array $checks, array $evidence, bool $internal): array
	{
		$rows = [];
		foreach($checks as $check) if(in_array($check['feature'], Items_Service_OptionRules::VERSIONS, true)) $rows[] = ['key' => 'version', 'label' => $this->t('INQUIRY_SUMMARY_VERSION'), 'value' => $this->version($check, $evidence['cooling_capacity_kW'] ?? null, self::refrigerant($evidence))];
		foreach($checks as $check) {
			$value = implode(', ', $check['options']);
			if(!empty($check['open'])) $value .= ' · '.$this->t('INQUIRY_SUMMARY_CHECK_OPEN', [implode(', ', array_map(fn(string $label): string => $this->t($label), $check['open']))]);
			if($internal) $value .= ' · '.$this->t('INQUIRY_SUMMARY_CHECK_'.strtoupper($check['feature']));
			$rows[] = ['key' => 'check', 'label' => $this->feature($check), 'value' => $value];
		}
		return $rows;
	}

	public function feature(array $check): string
	{
		return $this->t('INQUIRY_SUMMARY_FEATURE_'.strtoupper($check['feature']), [(string)($check['variant'] ?? '')]);
	}

	// "The 25.15 kW and the reserve apply to the base unit with R454B. We check the requested version with R513A for your
	// operating point." Missing values are left out; nothing is claimed for the version.
	public function version(array $check, $capacity, ?string $refrigerant): string
	{
		$capacity = is_numeric($capacity) ? $this->number($capacity, 2) : null;
		$base = $this->t('INQUIRY_SUMMARY_VERSION_BASE'.($capacity !== null ? '_CAPACITY' : '').($refrigerant !== null ? '_REFRIGERANT' : ''), array_values(array_filter([$capacity, $refrigerant], static fn($value): bool => $value !== null)));
		return $base.' '.$this->t('INQUIRY_SUMMARY_VERSION_'.strtoupper($check['feature']), [(string)($check['variant'] ?? '')]);
	}

	// Refrigerant of the calculated base unit when all its compressors share one.
	public static function refrigerant(array $evidence): ?string
	{
		$refrigerants = array_values(array_unique(array_map(static fn($compressor): string => is_array($compressor) ? (string)($compressor['curve']['refrigerant'] ?? '') : '', (array)($evidence['compressors'] ?? []))));
		return count($refrigerants) === 1 && $refrigerants[0] !== '' ? $refrigerants[0] : null;
	}

	// Public confirmation of a stored inquiry, taken field by field from its build() result: number, model, the known net sum
	// and the titles still without a price. Without verified evidence only the number remains; nothing internal is returned.
	public function confirmation(array $summary, array $row): array
	{
		$result = ['number' => (int)$row['id'], 'model' => null, 'total' => null, 'complete' => false, 'open' => []];
		$machine = $summary['machine'] ?? null;
		if($machine === null) return $result;
		$result['model'] = $machine['title'] !== '' ? $machine['title'] : $machine['sku'];
		$totals = $machine['equipment']['totals'] ?? null; $commercial = $machine['evidence']['commercial'] ?? null;
		if(is_array($totals)) {
			if($totals['known'] !== null) $result['total'] = $this->number($totals['known'], 2).' '.$totals['currency'];
			$result['complete'] = $totals['complete'];
			foreach($machine['equipment']['selected'] as $entry) if($entry['status'] === 'on_request') $result['open'][] = $entry['title'];
		} elseif(is_array($commercial) && is_numeric($commercial['public_price']['price'] ?? null)) {
			$result['total'] = $this->number($commercial['public_price']['price'], 2).' '.(string)($commercial['public_price']['currency'] ?? '');
			$result['complete'] = true;
		}
		// A machine price on request is named as open as well, never as zero.
		if($result['total'] === null && (is_array($totals) || (is_array($commercial) && array_key_exists('public_price', $commercial)))) array_unshift($result['open'], $result['model']);
		return $result;
	}

	// "30 Massen-%", "30 Vol.-%" or "30 %" with an open basis.
	public function concentration($percent, ?string $basis): string
	{
		return $this->t('INQUIRY_SUMMARY_CONCENTRATION_'.strtoupper($basis ?? 'unknown'), [$this->number($percent)]);
	}

	// Maintained supply data of a delivery: mixture form with its documented concentration and the content of one container;
	// with the documented number of a delivery orderable in containers the delivered amount ("Gebinde: 3 × 20 l = 60 l").
	public function supply(array $supply, ?int $quantity = null): string
	{
		return implode(' · ', array_filter([
			match($supply['form'] ?? null) { 'ready' => $this->t('INQUIRY_SUMMARY_SUPPLY_READY', [$this->concentration($supply['percent'], $supply['basis'])]), 'concentrate' => $this->t('INQUIRY_SUMMARY_SUPPLY_CONCENTRATE'), default => '' },
			!isset($supply['pack']) ? '' : ($quantity === null || empty($supply['quantity']) ? $this->t('INQUIRY_SUMMARY_SUPPLY_PACK', [$this->amount($supply['pack'])])
				: $this->t('INQUIRY_SUMMARY_SUPPLY_QUANTITY', [$quantity, $this->amount($supply['pack']), $this->amount($supply['pack'], $quantity)]))]));
	}

	// "20 l", "12,5 kg": the content of one container, or of a number of them.
	public function amount(array $pack, int $quantity = 1): string
	{
		return $this->number(round((float)$pack['amount'] * $quantity, 3)).' '.$pack['unit'];
	}

	// Price of a documented option: the unit price, for several containers with the line total ("3 × 135,80 EUR = 407,40 EUR").
	public function line(array $entry, callable $money): string
	{
		$quantity = (int)($entry['quantity'] ?? 1);
		if($quantity <= 1 || !is_numeric($entry['price'])) return $money($entry['price']);
		return $this->t('INQUIRY_SUMMARY_EQUIPMENT_LINE', [$quantity, $money($entry['price']), $money(Shops_Service_SelectionEquipment::amount(Shops_Service_SelectionEquipment::units($entry['price']) * $quantity))]);
	}

	// State of a delivery of the design's glycol type (see Shops_Service_SelectionEquipment::fluid()).
	public function fluid(array $fluid): string
	{
		return $this->t('INQUIRY_SUMMARY_FLUID_'.strtoupper($fluid['concentration']), [
			isset($fluid['percent']) ? $this->concentration($fluid['percent'], $fluid['basis']) : '',
			isset($fluid['design_percent']) ? $this->concentration($fluid['design_percent'], $fluid['design_basis']) : '']);
	}

	public function medium(string $medium): string
	{
		return in_array($medium, array_merge(['water'], Items_Service_FluidCorrection::MIXTURES), true) ? $this->t('INQUIRY_SUMMARY_MEDIUM_'.strtoupper($medium)) : $medium;
	}

	private function machineRows(array $machine, bool $internal): array
	{
		$e = $machine['evidence'];
		// The customer sees counts of item attributes only while the website shows their attribute; internal views see all.
		$hidden = !$internal && isset($e['attribute_snapshot']) ? Shops_Service_Bergcold::hiddenCounts((int)$e['attribute_snapshot']['ownerid'], (int)$e['machine']['id']) : [];
		$rows = [['label' => $this->t('INQUIRY_SUMMARY_MODEL'), 'value' => $machine['title']], ['label' => $this->t('INQUIRY_SUMMARY_SKU'), 'value' => $machine['sku']]];
		if(($e['stage_key'] ?? '') !== '') $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_STAGE'), 'value' => $this->stage((string)$e['stage_key'])];
		$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_COOLING'), 'value' => $this->number($e['cooling_capacity_kW'], 2).' kW'];
		$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_RESERVE'), 'value' => $this->number($e['deviation_percent'], 1).' % ('.$this->number($e['deviation_kW'], 2).' kW)'];
		// Hydraulic design values as calculated with the selection (absent in older evidence).
		if(($h = $e['hydraulics'] ?? null) && $h['status'] === 'calculated') {
			$kelvin = fn($value): string => rtrim(rtrim($this->number($value, 1), '0'), ',.').' K';
			$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_TEMPERATURES'), 'value' => $this->number($h['supply_degC'], 1).' / '.$this->number($h['return_degC'], 1).' °C'];
			$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_SPREAD'), 'value' => $kelvin($h['temperature_spread_K']['value'])];
			$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_DEMAND_FLOW'), 'value' => $this->number($h['required']['volume_flow_m3_h'], 2).' m³/h'];
			$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_DESIGN_FLOW'), 'value' => $this->number($h['machine']['volume_flow_m3_h'], 2).' m³/h ('.$kelvin($h['machine']['temperature_spread_K']).')'];
			if(in_array('hydraulic_adjustment_required', $h['hints'], true)) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_HYDRAULIC'), 'value' => $this->t('INQUIRY_SUMMARY_HYDRAULIC_ADJUSTMENT')];
			// A stated external differential pressure and the smallest sufficient pump pressure class (suggestion, nothing selected).
			if(($p = $h['pumps'] ?? null) && $p['required_external_bar'] !== null) {
				$classes = array_column($p['classes'], null, 'pressure_class'); $suggested = $classes[$p['suggested_class']] ?? null;
				$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_EXTERNAL_PRESSURE'), 'value' => $this->number($p['required_external_bar'], 2).' bar'];
				$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_PUMP_SUGGESTED'), 'value' => $suggested ? $this->t('INQUIRY_SUMMARY_PUMP_CLASS', [implode(', ', array_column($suggested['options'], 'option_code')), $this->number($suggested['available_pressure_bar'], 1)]) : $this->t('INQUIRY_SUMMARY_PUMP_NONE')];
			}
		}
		// A water-glycol estimate has no compressor COP and shows power only with a matching basis.
		if(($e['power_input_kW'] ?? null) !== null) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_POWER'), 'value' => $this->number($e['power_input_kW'], 2).' kW'];
		if(($e['compressor_cop'] ?? null) !== null) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_COP'), 'value' => $this->number($e['compressor_cop'], 2)];
		if(!in_array('compressor_count', $hidden, true)) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_COMPRESSORS'), 'value' => (string)(int)$e['compressor_count']];
		if(isset($e['circuit_count']) && !in_array('circuit_count', $hidden, true)) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_CIRCUITS'), 'value' => (string)(int)$e['circuit_count']];
		// Only a price the visitor was shown is documented; it is the net price of the article without equipment or shipping.
		if(is_array($e['commercial'] ?? null) && array_key_exists('public_price', $e['commercial'])) $rows[] = ['key' => 'price', 'label' => $this->t('INQUIRY_SUMMARY_PRICE'), 'value' => $this->price($e['commercial']['public_price'])];
		return $rows;
	}

	public function price(?array $price): string
	{
		if(!is_array($price) || !is_numeric($price['price'] ?? null)) return $this->t('INQUIRY_SUMMARY_PRICE_ON_REQUEST');
		$money = fn($value): string => $this->number($value, 2).' '.(string)($price['currency'] ?? '');
		if(!is_numeric($price['special_price'] ?? null)) return $money($price['price']);
		return $this->t(is_numeric($price['discount_percent'] ?? null) ? 'INQUIRY_SUMMARY_PRICE_SPECIAL' : 'INQUIRY_SUMMARY_PRICE_SPECIAL_PLAIN', [$money($price['price']), $money($price['list_price']), $this->number($price['discount_percent'] ?? 0)]);
	}

	private function technicalRows(array $machine): array
	{
		$e = $machine['evidence'];
		$method = (string)($e['calculation_version'] ?? '');
		$rows = [['label' => $this->t('INQUIRY_SUMMARY_METHOD'), 'value' => $this->t('INQUIRY_SUMMARY_METHOD_COOLING').($method !== '' ? ' ('.$method.')' : '')]];
		if(isset($e['point']['Te_degC'], $e['point']['Tc_degC'])) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_POINT'), 'value' => 'Te '.$this->number($e['point']['Te_degC'], 1).' °C / Tc '.$this->number($e['point']['Tc_degC'], 1).' °C'];
		if(is_array($machine['publication'])) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_PUBLICATION'), 'value' => (string)$machine['publication']['publication_key'].' · r'.(int)$machine['publication']['revision']];
		$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_SOURCE'), 'value' => $this->t($machine['public'] ? 'INQUIRY_SUMMARY_SOURCE_PUBLIC' : 'INQUIRY_SUMMARY_SOURCE_INTERNAL').($machine['saved_at'] ? ' · '.$machine['saved_at'].' UTC' : '')];
		// Water-glycol: the water reference, the factor and the profile revision actually used.
		if(is_array($fluid = $e['fluid_correction'] ?? null)) {
			$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_FLUID'), 'value' => $this->number($fluid['reference']['cooling_capacity_kW'], 2).' kW × '.$fluid['factors']['cooling_capacity'].' · '.$fluid['profile']['dataset_key'].' r'.(int)$fluid['profile']['revision']];
			if($fluid['level'] !== 'confirmed') $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_WARNING'), 'value' => $this->t('INQUIRY_SUMMARY_WARNING_FLUID')];
		}
		// Hydraulic basis: design profile and fluid data revisions, or why no hydraulic values were calculated.
		if(is_array($h = $e['hydraulics'] ?? null)) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_HYDRAULIC_BASIS'), 'value' => $h['status'] === 'calculated'
			? $h['profile']['dataset_key'].' r'.(int)$h['profile']['revision'].' · '.$h['fluid']['dataset_key'].' r'.(int)$h['fluid']['revision'].' · '.$this->t('INQUIRY_SUMMARY_DENSITY_REFERENCE')
				.(isset($h['pumps']) ? ' · '.$this->t('INQUIRY_SUMMARY_PUMP_LOSS', [$this->number($h['pumps']['internal_pressure_loss_bar'], 2)]) : '')
			: $this->t('INQUIRY_SUMMARY_HYDRAULIC_UNAVAILABLE').': '.implode(', ', $h['reasons'])];
		$rows[] = ['label' => $this->t('INQUIRY_SUMMARY_STATUS'), 'value' => $this->t('INQUIRY_SUMMARY_STATUS_PRELIMINARY')];
		$warnings = [];
		foreach((array)($e['compressors'] ?? []) as $compressor) {
			if(($compressor['operating_region']['status'] ?? null) !== 'inside' || ($compressor['package']['status'] ?? null) !== 'approved') $warnings['INQUIRY_SUMMARY_WARNING_EVIDENCE'] = true;
			if(isset($compressor['curve']['refrigerant_assignment'])) $warnings['INQUIRY_SUMMARY_WARNING_REFRIGERANT'] = true;
		}
		foreach(array_keys($warnings) as $key) $rows[] = ['label' => $this->t('INQUIRY_SUMMARY_WARNING'), 'value' => $this->t($key)];
		return $rows;
	}

	private function subject(array $selection, array $settings, array $data, ?array $machine): string
	{
		$required = $machine['evidence']['inputs']['required_cooling_kW'] ?? $selection['inputs']['required_cooling_kW'] ?? $data[$settings['capacity_field'] ?? ''] ?? null;
		// Evidence stores canonical decimals such as "2e1"; form values may use a decimal comma.
		$required = is_numeric($required) ? (float)$required : Shops_Service_InquirySelection::decimal($required);
		$capacity = $required !== null ? $this->number($required) : '';
		// The model designation keeps the subject short; product titles usually repeat the product type.
		if($machine !== null && !isset($machine['error'])) return $this->t('INQUIRY_SUMMARY_SUBJECT_MODEL', [$machine['sku'] ?: $machine['title'], $capacity]);
		return $capacity !== '' ? $this->t('INQUIRY_SUMMARY_SUBJECT_CAPACITY', [$capacity]) : $this->t('INQUIRY_SUMMARY_SUBJECT');
	}

	private function name(array $data): string
	{
		$first = $this->first($data, ['firstname', 'vorname']); $last = $this->first($data, ['lastname', 'nachname']);
		$name = trim($first.' '.$last);
		return $name !== '' ? $name : $this->first($data, ['name', 'ansprechpartner', 'contactperson']);
	}

	// An earlier answer of the visitor as label and readable value (used to explain highlighted equipment groups).
	public function answer(array $definition, $value): array
	{
		return ['label' => $this->t((string)($definition['label'] ?? '') ?: ucfirst(str_replace(['_', '-'], ' ', (string)($definition['name'] ?? '')))), 'value' => $this->value($value, $definition)];
	}

	private function value($value, array $definition): string
	{
		if(is_array($value)) return implode(', ', array_filter(array_map(fn($item) => $this->value($item, $definition), $value), 'strlen'));
		if($value === null || is_bool($value) || !is_scalar($value)) return '';
		$value = trim((string)$value);
		if($value === '') return '';
		$type = $definition['type'] ?? '';
		if($type === 'checkbox') return $this->t(in_array($value, ['1', 'on', 'yes'], true) ? 'INQUIRY_SUMMARY_YES' : 'INQUIRY_SUMMARY_NO');
		$options = is_array($definition['options'] ?? null) ? $definition['options'] : [];
		if(array_key_exists($value, $options)) return $this->t((string)$options[$value]);
		if($type === 'number' && ($number = Shops_Service_InquirySelection::decimal($value)) !== null) $value = $this->number($number);
		$unit = trim((string)($definition['unit'] ?? ''));
		return $unit !== '' ? $value.' '.$unit : $value;
	}

	private function stage(string $key): string
	{
		$label = $this->t('INQUIRY_SUMMARY_STAGE_'.strtoupper($key));
		return $label === 'INQUIRY_SUMMARY_STAGE_'.strtoupper($key) ? $key : $label;
	}

	// Locale number of a stored value, also of a normalized decimal such as 5e1; without precision as many decimals as it has.
	public function number($value, ?int $precision = null): string
	{
		$value = (float)$value;
		if($precision === null) { $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.'); $precision = ($dot = strpos($text, '.')) === false ? 0 : strlen($text) - $dot - 1; }
		return $this->locale === 'de_DE' ? number_format($value, $precision, ',', '.') : number_format($value, $precision, '.', ',');
	}

	private function t(string $key, array $args = []): string
	{
		return ($this->translate)($key, $args);
	}

	private function first(array $data, array $keys): string
	{
		foreach($keys as $key) if(is_scalar($data[$key] ?? null) && trim((string)$data[$key]) !== '') return trim((string)$data[$key]);
		return '';
	}

	private static function collect(array $fields, array &$definitions): void
	{
		foreach($fields as $field) {
			if(!is_array($field) || !is_string($field['name'] ?? null)) continue;
			$definitions[$field['name']] = $field;
			foreach((array)($field['depends'] ?? []) as $children) if(is_array($children)) self::collect($children, $definitions);
		}
	}

	// Label, type, unit and chosen option of each answered visible field, stored with the inquiry (`_fields`), so a later
	// change or removal of a form field neither reinterprets nor hides the meaning of an earlier answer.
	public static function definitions(array $config, array $values): array
	{
		$definitions = $out = [];
		foreach($config as $step => $fields) if($step !== '_settings' && is_array($fields)) self::collect($fields, $definitions);
		foreach($values as $name => $value) {
			$definition = $definitions[$name] ?? null;
			if(!$definition || ($definition['type'] ?? '') === 'hidden' || $value === null || $value === '' || $value === [] || !is_scalar($value)) continue;
			$entry = array_filter(['label' => $definition['label'] ?? null, 'type' => $definition['type'], 'unit' => $definition['unit'] ?? null], static fn($value): bool => $value !== null && $value !== '');
			if(is_array($definition['options'] ?? null) && array_key_exists((string)$value, $definition['options'])) $entry['options'] = [(string)$value => $definition['options'][(string)$value]];
			$out[$name] = $entry;
		}
		return $out;
	}

	// Rows are rendered as an escaped HTML table for notifications.
	public static function html(array $summary): string
	{
		$html = '';
		foreach($summary['sections'] as $section) {
			$html .= '<h3 style="margin: 16px 0 6px;">'.htmlspecialchars($section['title']).'</h3><table style="width: 100%; border-collapse: collapse;">';
			foreach($section['rows'] as $row) $html .= '<tr><td style="padding: 5px; width: 40%; font-weight: bold; border-bottom: 1px solid #ddd;">'.htmlspecialchars($row['label']).'</td><td style="padding: 5px; border-bottom: 1px solid #ddd;">'.nl2br(htmlspecialchars($row['value'])).'</td></tr>';
			$html .= '</table>';
		}
		foreach($summary['notes'] as $note) $html .= '<p style="margin-top: 12px; font-size: 90%;">'.htmlspecialchars($note).'</p>';
		return $html;
	}
}
