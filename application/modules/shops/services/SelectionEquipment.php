<?php

// Public equipment choice for the article selected in a product selection. Groups and options are the article's maintained
// item options (itemoptset/itemopt) with their existing price states; the form configuration only names the step and field,
// optional hints from earlier answers and explicitly maintained alternatives and packages. Nothing here is manufacturer specific.
class Shops_Service_SelectionEquipment
{
	public const POLICY = 'selection_equipment_v1';
	// Exception code of a submission whose equipment, prices or availability changed after they were shown.
	public const CHANGED = 4091;
	private const MAX_TOKENS = 60;
	private const MAX_INCLUDED = 60;

	// Validates `_settings.selection.equipment`; the hidden field carries the visitor's choice behind the model choice step.
	public static function settings(array $steps, array $equipment, string $itemField): array
	{
		if(array_diff(array_keys($equipment), ['step', 'field', 'hints', 'rules'])) throw new InvalidArgumentException('Unknown equipment setting');
		$order = array_map('strval', array_keys($steps)); $fields = $positions = [];
		foreach($steps as $id => $definitions) foreach($definitions as $field) { $fields[$field['name']] = $field; $positions[$field['name']] = array_search((string)$id, $order, true); }
		$step = $equipment['step'] ?? null; $name = $equipment['field'] ?? null;
		if((!is_string($step) && !is_int($step)) || !in_array((string)$step, $order, true) || !isset($positions[$itemField]) || array_search((string)$step, $order, true) <= $positions[$itemField]) throw new InvalidArgumentException('Invalid equipment step');
		$index = array_search((string)$step, $order, true);
		if(!is_string($name) || !isset($fields[$name]) || $positions[$name] !== $index || $fields[$name]['type'] !== 'hidden' || !empty($fields[$name]['required']) || isset($fields[$name]['depends_on']) || !empty($fields[$name]['default']) || !empty($fields[$name]['value'])) throw new InvalidArgumentException('Invalid equipment field');
		$text = static fn($value): bool => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255;
		$list = static fn($value, int $max): bool => is_array($value) && array_is_list($value) && $value && count($value) <= $max;
		$hints = $equipment['hints'] ?? [];
		if(!is_array($hints) || !array_is_list($hints) || count($hints) > 50) throw new InvalidArgumentException('Invalid equipment hints');
		foreach($hints as $hint) {
			if(!is_array($hint) || array_diff(array_keys($hint), ['field', 'values', 'groups']) || !is_string($hint['field'] ?? null) || !isset($positions[$hint['field']]) || $positions[$hint['field']] > $index
				|| !$list($hint['values'] ?? null, 50) || array_filter($hint['values'], static fn($value): bool => !is_string($value) && !is_int($value)) || !$list($hint['groups'] ?? null, 20) || array_filter($hint['groups'], static fn($group): bool => !$text($group))) throw new InvalidArgumentException('Invalid equipment hint');
		}
		$reference = static fn($ref): bool => is_array($ref) && !array_diff(array_keys($ref), ['group', 'code', 'title']) && (!isset($ref['group']) || $text($ref['group'])) && (isset($ref['code']) xor isset($ref['title'])) && $text($ref['code'] ?? $ref['title']);
		$rules = $equipment['rules'] ?? [];
		if(!is_array($rules) || !array_is_list($rules) || count($rules) > 100) throw new InvalidArgumentException('Invalid equipment rules');
		foreach($rules as $rule) {
			$valid = is_array($rule) && match($rule['type'] ?? null) {
				'one_of' => (isset($rule['group']) xor isset($rule['options'])) ? (isset($rule['group']) ? !array_diff(array_keys($rule), ['type', 'group']) && $text($rule['group']) : !array_diff(array_keys($rule), ['type', 'options']) && $list($rule['options'], 50) && count($rule['options']) > 1 && !array_filter($rule['options'], static fn($ref): bool => !$reference($ref))) : false,
				'includes' => !array_diff(array_keys($rule), ['type', 'option', 'includes']) && $reference($rule['option'] ?? null) && $list($rule['includes'] ?? null, 50) && !array_filter($rule['includes'], static fn($ref): bool => !$reference($ref)),
				default => false,
			};
			if(!$valid) throw new InvalidArgumentException('Invalid equipment rule');
		}
		return ['step' => (string)$step, 'field' => $name, 'hints' => $hints, 'rules' => $rules];
	}

	// Stable identity of a group or option across identical re-imports: group title plus option code (or title without code),
	// the same identity the option import uses. Row IDs and ordering are not part of it.
	public static function key(string $group, string $identity = ''): string
	{
		return substr(hash('sha256', json_encode([trim($group), $identity], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
	}

	// Public machine price shown with the chosen candidate (special price, else list price); null when it was on request.
	public static function base(array $candidate): ?array
	{
		if(($candidate['base_price'] ?? null) === null) return null;
		return ['list_price' => $candidate['base_price'], 'special_price' => $candidate['offer_price'] ?? null, 'price' => $candidate['offer_price'] ?? $candidate['base_price'], 'currency' => $candidate['currency'], 'discount_percent' => $candidate['discount_percent'] ?? null];
	}

	// "<offer digest>:<o:key>,<g:key>,…" as written by the page; null for a malformed value.
	public static function parse($value): ?array
	{
		if($value === null || $value === '') return ['digest' => null, 'tokens' => []];
		if(!is_string($value) || !preg_match('/^([a-f0-9]{64}):((?:[og]:[a-f0-9]{16})(?:,[og]:[a-f0-9]{16})*)?$/D', $value, $match)) return null;
		$tokens = ($match[2] ?? '') === '' ? [] : explode(',', $match[2]);
		if(count($tokens) > self::MAX_TOKENS || count($tokens) !== count(array_unique($tokens))) return null;
		return ['digest' => $match[1], 'tokens' => $tokens];
	}

	// Current offer for one public article and the visitor's choice. $base is the public price shown with the model (E2A) or
	// null (on request); with $pricesShown false no option price or total is part of the result. $describe formats a hint
	// answer of an earlier field; $labels names earlier shown options so removed choices can be named.
	public function offer(array $item, ?array $base, bool $pricesShown, array $equipment, array $definitions, array $values, $value, array $labels = [], ?callable $describe = null): array
	{
		$offer = ['machine' => ['itemid' => (int)$item['id'], 'sku' => (string)$item['sku'], 'title' => trim((string)($item['shoptitle'] ?? '')) ?: (string)$item['title']],
			'prices_shown' => $pricesShown, 'base' => $pricesShown ? $base : null, 'currency' => $pricesShown ? ($base['currency'] ?? null) : null, 'field' => $equipment['field'],
			'groups' => [], 'reasons' => [], 'removed' => [], 'conflict' => false, 'available' => true];
		$groups = (new Shops_Model_DbTable_Itemoptset())->getInquiryGroups((int)$item['id']);
		$options = (new Shops_Model_DbTable_Itemopt())->getInquiryOptions((int)$item['id']);
		if(count($groups) > Shops_Model_DbTable_Itemoptset::INQUIRY_GROUP_LIMIT || count($options) > Shops_Model_DbTable_Itemopt::INQUIRY_OPTION_LIMIT) {
			$offer['available'] = false; $offer['reasons'][] = 'equipment_scan_limit'; $groups = $options = [];
		}
		usort($groups, static fn($a, $b): int => [(int)$a['ordering'], (int)$a['id']] <=> [(int)$b['ordering'], (int)$b['id']]);
		$titles = $byTitle = [];
		foreach($groups as $group) {
			$title = trim((string)$group['title']);
			if($title === '') continue;
			$titles[(int)$group['id']] = $title;
			$byTitle[$title] ??= ['key' => self::key($title), 'title' => $title, 'options' => [], 'hints' => [], 'one_of' => false];
		}
		$currency = $base['currency'] ?? (string)$item['currency'];
		$all = [];
		foreach($options as $option) {
			$group = $titles[(int)$option['optsetid']] ?? null;
			$title = trim((string)$option['title']); $code = trim((string)$option['sku']);
			if($group === null || ($title === '' && $code === '')) continue;
			$key = self::key($group, $code !== '' ? 'code:'.$code : 'title:'.$title);
			if(isset($all[$key])) { $offer['reasons'][] = 'equipment_duplicate_identity'; error_log('Selection equipment skipped a duplicate option identity of item '.(int)$item['id']); continue; }
			$state = $this->state($option, $currency);
			if($state['status'] === 'unavailable') continue;
			$text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$option['description']), ENT_QUOTES, 'UTF-8')));
			$short = mb_strlen($text) > 160 ? rtrim(mb_substr($text, 0, mb_strrpos(mb_substr($text, 0, 160), ' ') ?: 160)).' …' : $text;
			$all[$key] = ['key' => $key, 'itemoptid' => (int)$option['id'], 'group' => $group, 'group_key' => $byTitle[$group]['key'], 'code' => $code, 'title' => $title !== '' ? $title : $code,
				'summary' => $short, 'description' => $short !== $text ? $text : '', 'status' => $state['status'], 'price' => $pricesShown && $state['status'] === 'priced' ? $state['units'] : null,
				'review' => $state['review'], 'uom' => trim((string)$option['uom']), 'selected' => false, 'package' => null, 'includes' => [], 'one_of' => []];
			$byTitle[$group]['options'][] = $key;
		}
		// Explicit rules only; options of one group are combinable unless a rule names them as alternatives.
		$resolve = function(array $ref) use ($all): ?string {
			$identity = isset($ref['code']) ? 'code:'.trim($ref['code']) : 'title:'.trim($ref['title']);
			if(isset($ref['group'])) { $key = self::key($ref['group'], $identity); return isset($all[$key]) ? $key : null; }
			$found = array_keys(array_filter($all, static fn($option): bool => (isset($ref['code']) ? 'code:'.$option['code'] : 'title:'.$option['title']) === $identity));
			return count($found) === 1 ? $found[0] : null;
		};
		$selectable = static fn(?string $key): bool => $key !== null && in_array($all[$key]['status'], ['priced', 'on_request'], true);
		$sets = [];
		foreach($equipment['rules'] as $rule) {
			if($rule['type'] === 'one_of') {
				$keys = isset($rule['group']) ? ($byTitle[trim($rule['group'])]['options'] ?? []) : array_map($resolve, $rule['options']);
				$keys = array_values(array_unique(array_filter($keys, $selectable)));
				if(count($keys) < 2) continue;
				$sets[] = $keys;
				foreach($keys as $key) $all[$key]['one_of'][] = count($sets) - 1;
				if(isset($rule['group'])) $byTitle[trim($rule['group'])]['one_of'] = true;
			} else {
				$package = $resolve($rule['option']);
				if(!$selectable($package)) continue;
				foreach(array_map($resolve, $rule['includes']) as $key) if($key !== null && $key !== $package && $all[$key]['status'] !== 'included') $all[$package]['includes'][] = $key;
				$all[$package]['includes'] = array_values(array_unique($all[$package]['includes']));
			}
		}
		$digest = Items_Service_BergcoldSelection::digest(['policy' => self::POLICY, 'machine' => $offer['machine']['sku'], 'prices_shown' => $pricesShown, 'base' => $offer['base'], 'sets' => $sets,
			'options' => array_values(array_map(static fn($option): array => [$option['key'], $option['group'], $option['code'], $option['title'], $option['status'], $option['price'], $option['includes']], $all))]);
		// The visitor's choice: unknown, unselectable or superseded entries are dropped and named, never replaced by others.
		$parsed = self::parse($value);
		$supplier = [];
		foreach($parsed['tokens'] ?? [] as $token) {
			[$type, $key] = explode(':', $token);
			$group = $type === 'g' ? array_values(array_filter($byTitle, static fn($group): bool => $group['key'] === $key))[0] ?? null : null;
			if($type === 'o' && isset($all[$key]) && $selectable($key)) $all[$key]['selected'] = true;
			elseif($group !== null && array_filter($group['options'], $selectable)) $supplier[$group['key']] = true;
			else $offer['removed'][] = $labels[$token] ?? '';
		}
		foreach($sets as $keys) {
			$chosen = array_values(array_filter($keys, static fn($key): bool => $all[$key]['selected']));
			foreach(array_slice($chosen, 1) as $key) { $all[$key]['selected'] = false; $offer['conflict'] = true; }
		}
		foreach($all as $key => $option) if($option['selected']) foreach($option['includes'] as $component) {
			$all[$component]['selected'] = false; $all[$component]['package'] = $key;
		}
		foreach($equipment['hints'] as $hint) {
			$answer = $values[$hint['field']] ?? null;
			$given = is_array($answer) ? array_map('strval', $answer) : (is_scalar($answer) ? [(string)$answer] : []);
			if(!array_intersect($given, array_map('strval', $hint['values']))) continue;
			$row = $describe ? $describe($definitions[$hint['field']] ?? [], $answer) : ['label' => $hint['field'], 'value' => implode(', ', $given)];
			foreach($hint['groups'] as $title) if(isset($byTitle[trim($title)]) && !in_array($row, $byTitle[trim($title)]['hints'], true)) $byTitle[trim($title)]['hints'][] = $row;
		}
		$tokens = []; $known = $pricesShown && isset($base['price']) ? self::units($base['price']) : null; $open = $known === null;
		foreach($byTitle as $title => $group) {
			if(!$group['options']) { unset($byTitle[$title]); continue; }
			$byTitle[$title]['options'] = array_map(static fn($key): array => $all[$key], $group['options']);
			$byTitle[$title]['supplier'] = isset($supplier[$group['key']]);
			if($byTitle[$title]['supplier']) { $tokens[] = 'g:'.$group['key']; $open = true; }
			foreach($group['options'] as $key) if($all[$key]['selected']) {
				$tokens[] = 'o:'.$key;
				if($all[$key]['status'] === 'priced' && $known !== null) $known += $all[$key]['price']; else $open = true;
			}
		}
		$offer['groups'] = array_values($byTitle);
		$offer['digest'] = $digest;
		$offer['value'] = $digest.':'.implode(',', $tokens);
		$offer['valid'] = $parsed !== null && ($value === '' || $value === null || ($parsed['digest'] === $digest && !$offer['removed'] && !$offer['conflict'] && !array_diff($parsed['tokens'], $tokens)));
		$offer['totals'] = $pricesShown ? ['known' => $known === null ? null : self::amount($known), 'complete' => !$open, 'currency' => $offer['currency']] : null;
		return $offer;
	}

	// Documented choice for the inquiry evidence: what the visitor saw and chose, without descriptions or other options.
	public static function evidence(array $offer): array
	{
		$selected = $included = $supplier = []; $reviews = []; $standard = 0;
		foreach($offer['groups'] as $group) {
			if($group['supplier']) $supplier[] = ['group' => $group['title']];
			foreach($group['options'] as $option) {
				$entry = ['group' => $group['title'], 'code' => $option['code'], 'title' => $option['title']];
				if($option['status'] === 'included') { if(++$standard <= self::MAX_INCLUDED) $included[] = $entry; continue; }
				$entry = ['itemoptid' => $option['itemoptid'], 'key' => $option['key']] + $entry;
				if(!$option['selected'] && $option['package'] === null) continue;
				$status = $option['package'] !== null ? 'package' : $option['status'];
				$selected[] = $entry + ['status' => $status, 'quantity' => '1.0000', 'uom' => $option['uom'], 'price' => $offer['prices_shown'] && $status === 'priced' ? self::amount($option['price']) : null,
					'currency' => $offer['prices_shown'] && $status === 'priced' ? $offer['currency'] : null] + ($status === 'package' ? ['package' => $option['package']] : []) + ($option['review'] ? ['review' => $option['review']] : []);
				if($status === 'on_request') $reviews['equipment_price_on_request'] = true;
			}
		}
		if(array_filter($selected, static fn($entry): bool => $entry['status'] !== 'package')) $reviews['equipment_compatibility_unverified'] = true;
		if($supplier) $reviews['equipment_supplier_choice'] = true;
		return ['version' => 1, 'policy' => self::POLICY, 'offer_sha256' => $offer['digest'], 'machine' => $offer['machine'], 'prices_shown' => $offer['prices_shown'],
			'base' => $offer['base'], 'selected' => $selected, 'supplier' => $supplier, 'included' => $included, 'included_complete' => $standard <= self::MAX_INCLUDED,
			'totals' => $offer['totals'], 'reviews' => array_keys($reviews)];
	}

	// Public state of an option. Only an explicit 0 is included equipment; empty, invalid, other negative values, foreign
	// currencies and option price rules are "on request" here (documents keep their own historical interpretation).
	private function state(array $option, string $currency): array
	{
		$units = self::units($option['price']);
		if($units === null) return ['status' => 'on_request', 'units' => null, 'review' => 'price_missing'];
		if($units === 0) return ['status' => 'included', 'units' => 0, 'review' => null];
		if($units === -20000) return ['status' => 'unavailable', 'units' => null, 'review' => null];
		if($units === -10000) return ['status' => 'on_request', 'units' => null, 'review' => null];
		if($units < 0) return ['status' => 'on_request', 'units' => null, 'review' => 'price_invalid'];
		if(!empty($option['currency']) && $option['currency'] !== $currency) return ['status' => 'on_request', 'units' => null, 'review' => 'currency'];
		if(trim((string)$option['priceruleaction']) !== '' || (self::units($option['priceruleamount']) ?? 0) !== 0) return ['status' => 'on_request', 'units' => null, 'review' => 'price_rule'];
		return ['status' => 'priced', 'units' => $units, 'review' => null];
	}

	public static function units($value): ?int
	{
		return is_numeric($value) && is_finite((float)$value) && abs((float)$value) < 1e8 ? (int)round((float)$value * 10000) : null;
	}

	public static function amount(int $units): string
	{
		return ($units < 0 ? '-' : '').sprintf('%d.%04d', intdiv(abs($units), 10000), abs($units) % 10000);
	}
}
