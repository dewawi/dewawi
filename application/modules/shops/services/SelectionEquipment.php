<?php

// Public equipment choice for the article selected in a product selection. Groups and options are the article's maintained
// item options (itemoptset/itemopt) with their existing price states and generic option data (alternatives group, package
// contents, exclusions, requirements, delivery mode, recommendation, technical reference; see Items_Service_OptionRules).
// The form configuration only names the step and field, hints from earlier answers (optionally as requirements) and the
// older form rules for alternatives and packages. Nothing here is manufacturer specific.
class Shops_Service_SelectionEquipment
{
	public const POLICY = 'selection_equipment_v1';
	// Exception code of a submission whose equipment, prices or availability changed after they were shown.
	public const CHANGED = 4091;
	private const MAX_TOKENS = 60;
	private const MAX_INCLUDED = 60;
	private const MAX_REQUIREMENTS = 20;
	private const MAX_CHECKS = 12;
	private const MAX_QUESTION_FIELDS = 10;
	// Containers of one delivery chosen in a number (`o:<key>x<n>`); without a number one.
	public const MAX_QUANTITY = 999;
	// Field types a follow-up question may use (always optional).
	private const QUESTION_TYPES = ['text', 'number', 'textarea', 'select', 'radio', 'checkbox', 'date'];

	// Validates `_settings.selection.equipment`; the hidden field carries the visitor's choice in or behind the model choice step.
	public static function settings(array $steps, array $equipment, string $itemField): array
	{
		if(array_diff(array_keys($equipment), ['step', 'field', 'hints', 'rules', 'questions'])) throw new InvalidArgumentException('Unknown equipment setting');
		$order = array_map('strval', array_keys($steps)); $fields = $positions = [];
		foreach($steps as $id => $definitions) foreach($definitions as $field) { $fields[$field['name']] = $field; $positions[$field['name']] = array_search((string)$id, $order, true); }
		$step = $equipment['step'] ?? null; $name = $equipment['field'] ?? null;
		if((!is_string($step) && !is_int($step)) || !in_array((string)$step, $order, true) || !isset($positions[$itemField]) || array_search((string)$step, $order, true) < $positions[$itemField]) throw new InvalidArgumentException('Invalid equipment step');
		$index = array_search((string)$step, $order, true);
		if(!is_string($name) || !isset($fields[$name]) || $positions[$name] !== $index || $fields[$name]['type'] !== 'hidden' || !empty($fields[$name]['required']) || isset($fields[$name]['depends_on']) || !empty($fields[$name]['default']) || !empty($fields[$name]['value'])) throw new InvalidArgumentException('Invalid equipment field');
		$text = static fn($value): bool => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255;
		$list = static fn($value, int $max): bool => is_array($value) && array_is_list($value) && $value && count($value) <= $max;
		$hints = $equipment['hints'] ?? [];
		if(!is_array($hints) || !array_is_list($hints) || count($hints) > 50) throw new InvalidArgumentException('Invalid equipment hints');
		// `groups` names visible option groups, `components` alternatives groups of the options; `require` makes the answer an
		// equipment requirement: without a choice there (or a supplier choice) the total stays open.
		$names = static fn($value): bool => $list($value, 20) && !array_filter($value, static fn($name): bool => !$text($name));
		foreach($hints as $hint) {
			if(!is_array($hint) || array_diff(array_keys($hint), ['field', 'values', 'groups', 'components', 'require']) || !is_string($hint['field'] ?? null) || !isset($positions[$hint['field']]) || $positions[$hint['field']] > $index
				|| !$list($hint['values'] ?? null, 50) || array_filter($hint['values'], static fn($value): bool => !is_string($value) && !is_int($value))
				|| (!isset($hint['groups']) && !isset($hint['components'])) || (isset($hint['groups']) && !$names($hint['groups'])) || (isset($hint['components']) && !$names($hint['components']))
				|| (isset($hint['require']) && !is_bool($hint['require']))) throw new InvalidArgumentException('Invalid equipment hint');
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
		// Follow-up questions: optional fields of a later step that are asked only while a chosen option or package content brings
		// the named feature (Items_Service_OptionRules::FEATURES). A field may serve several features and is asked once.
		$questions = $equipment['questions'] ?? [];
		if(!is_array($questions) || !array_is_list($questions) || count($questions) > count(Items_Service_OptionRules::FEATURES)) throw new InvalidArgumentException('Invalid equipment question');
		$features = [];
		foreach($questions as $question) {
			if(!is_array($question) || array_diff(array_keys($question), ['feature', 'fields']) || !in_array($question['feature'] ?? null, Items_Service_OptionRules::FEATURES, true) || isset($features[$question['feature']])
				|| !$list($question['fields'] ?? null, self::MAX_QUESTION_FIELDS) || count(array_unique($question['fields'], SORT_REGULAR)) !== count($question['fields'])) throw new InvalidArgumentException('Invalid equipment question');
			$features[$question['feature']] = true;
			foreach($question['fields'] as $field) if(!is_string($field) || !isset($positions[$field]) || $positions[$field] <= $index || in_array($field, [$itemField, $name], true) || !in_array($fields[$field]['type'], self::QUESTION_TYPES, true)
				|| !empty($fields[$field]['required']) || isset($fields[$field]['depends_on'])) throw new InvalidArgumentException('Invalid equipment question');
		}
		// A question field is left out with its feature, so no other field may depend on it.
		$asked = array_merge([], ...array_column($questions, 'fields'));
		foreach($fields as $field) if(in_array($field['depends_on'] ?? null, $asked, true)) throw new InvalidArgumentException('Invalid equipment question');
		return ['step' => (string)$step, 'field' => $name, 'hints' => $hints, 'rules' => $rules] + ($questions ? ['questions' => $questions] : []);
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

	// "<offer digest>:<o:key>,<o:key>x<n>,<g:key>,…" as written by the page; null for a malformed value (also a repeated
	// option or a number of containers that is not a whole number from 1 to MAX_QUANTITY). Tokens are returned without "x1".
	public static function parse($value): ?array
	{
		if($value === null || $value === '') return ['digest' => null, 'tokens' => [], 'quantities' => []];
		$token = '(?:o:[a-f0-9]{16}(?:x[1-9][0-9]{0,2})?|g:[a-f0-9]{16})';
		if(!is_string($value) || !preg_match('/^([a-f0-9]{64}):('.$token.'(?:,'.$token.')*)?$/D', $value, $match)) return null;
		$tokens = $quantities = [];
		foreach(($match[2] ?? '') === '' ? [] : explode(',', $match[2]) as $token) {
			$quantity = strlen($token) > 18 ? (int)substr($token, 19) : 1;
			$token = substr($token, 0, 18);
			if(isset($tokens[$token])) return null;
			$tokens[$token] = $quantity > 1 ? $token.'x'.$quantity : $token;
			if($quantity > 1) $quantities[substr($token, 2)] = $quantity;
		}
		if(count($tokens) > self::MAX_TOKENS) return null;
		return ['digest' => $match[1], 'tokens' => array_values($tokens), 'quantities' => $quantities];
	}

	// Current offer for one public article and the visitor's choice. $base is the public price shown with the model (E2A) or
	// null (on request); with $pricesShown false no option price or total is part of the result. $describe formats a hint
	// answer of an earlier field; $labels names earlier shown options so removed choices can be named.
	// $medium: the design medium of the selection (see medium()), or null when unknown.
	// $rows: ['groups' => …, 'options' => …] maintained for the article when not read from the public site (quote takeover).
	public function offer(array $item, ?array $base, bool $pricesShown, array $equipment, array $definitions, array $values, $value, array $labels = [], ?callable $describe = null, ?array $medium = null, ?array $rows = null): array
	{
		$offer = ['machine' => ['itemid' => (int)$item['id'], 'sku' => (string)$item['sku'], 'title' => trim((string)($item['shoptitle'] ?? '')) ?: (string)$item['title']],
			'prices_shown' => $pricesShown, 'base' => $pricesShown ? $base : null, 'currency' => $pricesShown ? ($base['currency'] ?? null) : null, 'field' => $equipment['field'],
			'groups' => [], 'packages' => [], 'reasons' => [], 'removed' => [], 'conflict' => false, 'conflicts' => [], 'available' => true, 'required' => [], 'requirements' => []];
		$groups = $rows['groups'] ?? (new Shops_Model_DbTable_Itemoptset())->getInquiryGroups((int)$item['id']);
		$options = $rows['options'] ?? (new Shops_Model_DbTable_Itemopt())->getInquiryOptions((int)$item['id']);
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
		$all = $rules = [];
		// Checked on the complete option list before unavailable options are left out: a package whose content is missing,
		// ambiguous or not available is not offered; its other options and the inquiry stay usable.
		$blocked = Items_Service_OptionRules::blockedPackages(array_map(static fn($option): array => (array)$option, $options));
		foreach($options as $option) {
			$group = $titles[(int)$option['optsetid']] ?? null;
			$title = trim((string)$option['title']); $code = trim((string)$option['sku']);
			if($group === null || ($title === '' && $code === '')) continue;
			$key = self::key($group, $code !== '' ? 'code:'.$code : 'title:'.$title);
			if(isset($all[$key])) { $offer['reasons'][] = 'equipment_duplicate_identity'; error_log('Selection equipment skipped a duplicate option identity of item '.(int)$item['id']); continue; }
			$state = $this->state($option, $currency);
			if($state['status'] === 'unavailable') continue;
			if($code !== '' && isset($blocked[$code])) { $offer['reasons'][] = 'equipment_package_incomplete'; error_log('Selection equipment blocked package '.$code.' of item '.(int)$item['id'].': content '.($blocked[$code] !== '' ? $blocked[$code] : 'invalid')); continue; }
			$text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)$option['description']), ENT_QUOTES, 'UTF-8')));
			$short = mb_strlen($text) > 160 ? rtrim(mb_substr($text, 0, mb_strrpos(mb_substr($text, 0, 160), ' ') ?: 160)).' …' : $text;
			try { $technical = Items_Service_OptionRules::reference($option['technicalref'] ?? null); $features = Items_Service_OptionRules::features($option['technicalref'] ?? null); $supply = Items_Service_OptionRules::supply($option['technicalref'] ?? null); }
			catch(InvalidArgumentException $e) { $technical = $supply = null; $features = []; $offer['reasons'][] = 'equipment_rule_invalid'; }
			$all[$key] = ['key' => $key, 'itemoptid' => (int)$option['id'], 'group' => $group, 'group_key' => $byTitle[$group]['key'], 'code' => $code, 'title' => $title !== '' ? $title : $code,
				'summary' => $short, 'description' => $short !== $text ? $text : '', 'status' => $state['status'], 'price' => $pricesShown && $state['status'] === 'priced' ? $state['units'] : null,
				'review' => $state['review'], 'uom' => trim((string)$option['uom']), 'selected' => false, 'package' => null, 'includes' => [], 'one_of' => [],
				'delivery' => in_array($option['deliverymode'] ?? null, Items_Service_OptionRules::DELIVERY, true) ? $option['deliverymode'] : null, 'component' => trim((string)($option['configgroup'] ?? '')),
				'recommended' => !empty($option['recommended']), 'technical' => $technical, 'features' => $features, 'supply' => $supply, 'quantity' => 1, 'excludes' => [], 'requires' => [], 'replaced_by' => [], 'replaced' => false, 'replaces' => [], 'blocked' => false, 'fixed' => false];
			$rules[$key] = $option;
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
		// Maintained option data: codes name options of this article (unique codes only); unavailable options are not offered.
		$codes = [];
		foreach($all as $key => $option) if($option['code'] !== '') $codes[$option['code']][] = $key;
		$byCode = static fn(string $code): ?string => count($codes[$code] ?? []) === 1 ? $codes[$code][0] : null;
		foreach($rules as $key => $option) {
			try { $parsed = ['includes' => Items_Service_OptionRules::codes($option['includes'] ?? ''), 'excludes' => Items_Service_OptionRules::codes($option['excludes'] ?? ''), 'requires' => Items_Service_OptionRules::codes($option['requires'] ?? '', true)]; }
			catch(InvalidArgumentException $e) { $offer['reasons'][] = 'equipment_rule_invalid'; continue; }
			if(!$selectable($key)) continue;
			foreach(array_map($byCode, array_merge([], ...$parsed['includes'])) as $component) if($component !== null && $component !== $key && $all[$component]['status'] !== 'included') $all[$key]['includes'][] = $component;
			$all[$key]['includes'] = array_values(array_unique($all[$key]['includes']));
			foreach(array_map($byCode, array_merge([], ...$parsed['excludes'])) as $other) if($selectable($other) && $other !== $key) { $all[$key]['excludes'][] = $other; $all[$other]['excludes'][] = $key; }
			// A requirement names its alternatives and their groups; an alternative that is standard equipment meets it already.
			foreach($parsed['requires'] as $alternatives) {
				$tokens = $names = [];
				foreach($alternatives as $code) {
					$other = $byCode($code);
					$names[] = $other !== null ? $all[$other]['title'] : $code;
					if($other === null) continue;
					if($all[$other]['status'] === 'included') continue 2;
					array_push($tokens, 'o:'.$other, 'g:'.$all[$other]['group_key']);
				}
				$all[$key]['requires'][] = ['tokens' => array_values(array_unique($tokens)), 'names' => $names];
			}
		}
		// A package is not combinable with what its contents exclude.
		foreach($all as $key => $option) foreach($option['includes'] as $component) foreach($all[$component]['excludes'] as $other) {
			if($other !== $key && !in_array($other, $option['includes'], true)) { $all[$key]['excludes'][] = $other; $all[$other]['excludes'][] = $key; }
		}
		foreach($all as $key => $option) $all[$key]['excludes'] = array_values(array_unique($all[$key]['excludes']));
		// Options of one alternatives group exclude each other; a standard option there is replaced by a chosen alternative.
		$components = [];
		foreach($all as $key => $option) if($option['component'] !== '') $components[$option['component']][] = $key;
		foreach($components as $keys) {
			$choices = array_values(array_filter($keys, $selectable));
			if(count($choices) > 1) { $sets[] = $choices; foreach($choices as $key) $all[$key]['one_of'][] = count($sets) - 1; }
			foreach($keys as $key) if($all[$key]['status'] === 'included') $all[$key]['replaced_by'] = $choices;
		}
		// A package is an alternative to the other options of each set that holds one of its contents (also across several
		// alternatives groups): choosing it replaces them and choosing one of them replaces the package; other options stay.
		// A fixed factory package (delivered as a whole) is never dissolved by a single option: its competitors are not
		// combinable with it until the visitor deliberately switches; the factory packages are alternatives of each other.
		$fixed = array_keys(array_filter($all, static fn(array $option, string $key): bool => $option['includes'] && $option['delivery'] === 'factory' && $selectable($key), ARRAY_FILTER_USE_BOTH));
		foreach($fixed as $key) $all[$key]['fixed'] = true;
		foreach(array_merge(array_diff(array_keys($all), $fixed), $fixed) as $key) if($all[$key]['includes'] && $selectable($key)) foreach(array_slice($sets, 0) as $keys) {
			if(!array_intersect($keys, $all[$key]['includes'])) continue;
			$set = array_values(array_unique(array_merge(array_diff($keys, $all[$key]['includes']), [$key])));
			if(count($set) < 2 || in_array($set, $sets, true)) continue;
			if(in_array($key, $fixed, true)) { foreach(array_diff($set, [$key]) as $other) { $all[$key]['excludes'][] = $other; $all[$other]['excludes'][] = $key; } continue; }
			$sets[] = $set;
			foreach($set as $member) $all[$member]['one_of'][] = count($sets) - 1;
		}
		foreach($all as $key => $option) $all[$key]['excludes'] = array_values(array_unique($option['excludes']));
		if(count($fixed) > 1) { $sets[] = $fixed; foreach($fixed as $key) $all[$key]['one_of'][] = count($sets) - 1; }
		// Factory packages are offered first: recommended ones before the others, otherwise in their maintained order.
		$offer['packages'] = $fixed;
		usort($offer['packages'], static fn(string $a, string $b): int => (int)$all[$b]['recommended'] <=> (int)$all[$a]['recommended']);
		// Medium deliveries are compared with the design medium (see fluid()); a deviating one stays a deliberate wish that is
		// documented separately; nothing is derived from codes or titles.
		$supplies = array_keys(array_filter($all, static fn(array $option): bool => ($option['technical']['kind'] ?? null) === 'fluid_supply'));
		foreach($medium === null ? [] : $supplies as $key) $all[$key]['fluid'] = self::fluid($all[$key]['technical']['variant'], $all[$key]['supply'], $medium);
		// Option data is part of the digest only where maintained, so offers without it keep their digest; a medium delivery
		// binds the choice to the design medium it was checked against, with supply data also to its concentration.
		$supplied = array_filter($supplies, static fn(string $key): bool => $all[$key]['supply'] !== null);
		$digest = Items_Service_BergcoldSelection::digest(['policy' => self::POLICY, 'machine' => $offer['machine']['sku'], 'prices_shown' => $pricesShown, 'base' => $offer['base'], 'sets' => $sets,
			'options' => array_values(array_map(static function(array $option): array {
				$entry = [$option['key'], $option['group'], $option['code'], $option['title'], $option['status'], $option['price'], $option['includes']];
				$data = array_filter(['delivery' => $option['delivery'], 'component' => $option['component'], 'recommended' => $option['recommended'], 'excludes' => $option['excludes'], 'requires' => array_column($option['requires'], 'tokens'),
					'fluid' => ($option['technical']['kind'] ?? null) === 'fluid_supply' ? $option['technical']['variant'] : null, 'features' => $option['features'], 'supply' => $option['supply']]);
				return $data ? array_merge($entry, [$data]) : $entry;
			}, $all))] + ($supplies ? ['medium' => $medium['mixture'] ?? null] : []) + ($supplied ? ['design' => $medium] : []));
		// The visitor's choice: unknown, unselectable or superseded entries are dropped and named, never replaced by others.
		$parsed = self::parse($value);
		$supplier = [];
		foreach($parsed['tokens'] ?? [] as $token) {
			[$type, $key] = explode(':', $token = substr($token, 0, 18));
			$group = $type === 'g' ? array_values(array_filter($byTitle, static fn($group): bool => $group['key'] === $key))[0] ?? null : null;
			if($type === 'o' && isset($all[$key]) && $selectable($key)) $all[$key]['selected'] = true;
			elseif($group !== null && array_filter($group['options'], $selectable)) $supplier[$group['key']] = true;
			else $offer['removed'][] = $labels[$token] ?? '';
		}
		// A conflict names the kept and the dropped option, both offered to the visitor, so the correction can be stated.
		$conflict = static function(string $kept, string $dropped) use (&$all, &$offer): void {
			$all[$dropped]['selected'] = false; $offer['conflict'] = true;
			$pair = [$all[$kept]['title'], $all[$dropped]['title']];
			if(!in_array($pair, $offer['conflicts'], true)) $offer['conflicts'][] = $pair;
		};
		foreach($sets as $keys) {
			$chosen = array_values(array_filter($keys, static fn($key): bool => $all[$key]['selected']));
			foreach(array_slice($chosen, 1) as $key) $conflict($chosen[0], $key);
		}
		// Not combinable options: the first chosen (with its package contents) stays, a later one is a conflict.
		$present = $blocked = [];
		foreach($all as $key => $option) {
			if(!$option['selected'] || isset($present[$key])) continue;
			$adds = array_merge([$key], $option['includes']);
			if($by = array_values(array_intersect_key($blocked, array_flip($adds)))) { $conflict($by[0], $key); continue; }
			foreach($adds as $added) { $present[$added] = true; foreach($all[$added]['excludes'] as $other) $blocked[$other] ??= $key; }
		}
		foreach($all as $key => $option) if($option['selected']) foreach($option['includes'] as $component) {
			$all[$component]['selected'] = false; $all[$component]['package'] = $key;
		}
		// A number of containers only for a chosen delivery maintained as orderable in containers (never a package or a package
		// content); another number is not applied, so the choice is not valid.
		foreach($parsed['quantities'] ?? [] as $key => $quantity) if(!empty($all[$key]['selected']) && self::countable($all[$key])) $all[$key]['quantity'] = $quantity;
		$present = [];
		foreach($all as $key => $option) if($option['selected'] || $option['package'] !== null) $present[$key] = true;
		// A requirement is met by a chosen or packaged option; a supplier choice in a named group lets the inquiry be sent,
		// but the requirement stays open (status "supplier") until the supplier has chosen.
		$state = static function(array $tokens) use ($present, $supplier): string {
			$has = static fn(string $type, array $keys): bool => (bool)array_filter($tokens, static fn(string $token): bool => $token[0] === $type && isset($keys[substr($token, 2)]));
			return $has('o', $present) ? 'met' : ($has('g', $supplier) ? 'supplier' : 'open');
		};
		foreach($all as $key => $option) {
			$all[$key]['blocked'] = !isset($present[$key]) && (bool)array_intersect($option['excludes'], array_keys($present));
			$all[$key]['recommended'] = $option['recommended'] && $selectable($key) && !$all[$key]['blocked'] && (!isset($all[$key]['fluid']) || ($all[$key]['fluid']['concentration'] ?? null) === 'confirmed');
			$by = array_values(array_filter($option['replaced_by'], static fn($choice): bool => isset($present[$choice])));
			if($by) { $all[$key]['replaced'] = true; $all[$by[0]]['replaces'][] = $option['title']; }
			if(isset($present[$key])) foreach($option['requires'] as $requirement) if(($status = $state($requirement['tokens'])) !== 'met') $offer['requirements'][] = ['type' => 'option', 'group' => $option['group'], 'option' => $option['title'], 'requires' => $requirement['names'], 'status' => $status];
		}
		foreach($equipment['hints'] as $hint) {
			$answer = $values[$hint['field']] ?? null;
			$given = is_array($answer) ? array_map('strval', $answer) : (is_scalar($answer) ? [(string)$answer] : []);
			if(!array_intersect($given, array_map('strval', $hint['values']))) continue;
			$row = $describe ? $describe($definitions[$hint['field']] ?? [], $answer) : ['label' => $hint['field'], 'value' => implode(', ', $given)];
			$targets = [];
			foreach($hint['groups'] ?? [] as $title) array_push($targets, ...($byTitle[trim($title)]['options'] ?? []));
			foreach($hint['components'] ?? [] as $name) array_push($targets, ...($components[trim($name)] ?? []));
			$named = array_values(array_unique(array_merge(array_map('trim', $hint['groups'] ?? []), array_map(static fn($key): string => $all[$key]['group'], $targets))));
			foreach($named as $title) if(isset($byTitle[$title]) && !in_array($row, $byTitle[$title]['hints'], true)) $byTitle[$title]['hints'][] = $row;
			// A required answer is met by standard equipment or a chosen option in the named groups (a supplier choice leaves it open).
			$targets = array_values(array_unique($targets));
			if(empty($hint['require']) || array_filter($targets, static fn($key): bool => $all[$key]['status'] === 'included')) continue;
			$tokens = [];
			foreach($targets as $key) array_push($tokens, 'o:'.$key, 'g:'.$all[$key]['group_key']);
			$tokens = array_values(array_unique($tokens));
			$status = $state($tokens);
			$offer['required'][] = ['label' => $row['label'], 'value' => $row['value'], 'groups' => $named ?: array_map('trim', $hint['components'] ?? []), 'tokens' => $tokens, 'met' => $status === 'met', 'supplier' => $status === 'supplier'];
			if($status !== 'met') $offer['requirements'][] = ['type' => 'answer', 'label' => $row['label'], 'value' => $row['value'], 'groups' => $named ?: array_map('trim', $hint['components'] ?? []), 'status' => $status];
		}
		$tokens = []; $known = $pricesShown && isset($base['price']) ? self::units($base['price']) : null; $open = $known === null || $offer['requirements'];
		foreach($byTitle as $title => $group) {
			if(!$group['options']) { unset($byTitle[$title]); continue; }
			$byTitle[$title]['options'] = array_map(static fn($key): array => $all[$key], $group['options']);
			$byTitle[$title]['supplier'] = isset($supplier[$group['key']]);
			if($byTitle[$title]['supplier']) { $tokens[] = 'g:'.$group['key']; $open = true; }
			foreach($group['options'] as $key) if($all[$key]['selected']) {
				$tokens[] = 'o:'.$key.($all[$key]['quantity'] > 1 ? 'x'.$all[$key]['quantity'] : '');
				if($all[$key]['status'] === 'priced' && $known !== null) $known += $all[$key]['price'] * $all[$key]['quantity']; else $open = true;
			}
		}
		$offer['groups'] = array_values($byTitle);
		$offer['digest'] = $digest;
		$offer['value'] = $digest.':'.implode(',', $tokens);
		$offer['valid'] = $parsed !== null && ($value === '' || $value === null || ($parsed['digest'] === $digest && !$offer['removed'] && !$offer['conflict'] && !array_diff($parsed['tokens'], $tokens)));
		$offer['totals'] = $pricesShown ? ['known' => $known === null ? null : self::amount($known), 'complete' => !$open, 'currency' => $offer['currency']] : null;
		return $offer;
	}

	// Whether a number of containers can be chosen for an option: maintained as orderable in containers and not a package.
	public static function countable(array $option): bool
	{
		return !empty($option['supply']['quantity']) && !$option['includes'] && in_array($option['status'], ['priced', 'on_request'], true);
	}

	// Design medium of the validated operating conditions (Shops_Service_InquirySelection::coolingInputs): ['mixture' => 'water'
	// or a mixture of Items_Service_FluidCorrection::MIXTURES, 'basis' => concentration basis, 'percent' => concentration];
	// null without them.
	public static function medium(?array $inputs): ?array
	{
		return $inputs === null ? null : ['mixture' => (string)($inputs['fluid_mixture'] ?? 'water'), 'basis' => $inputs['fluid_concentration_basis'] ?? null, 'percent' => $inputs['fluid_concentration_percent'] ?? null];
	}

	// A medium delivery against the design medium: glycol type, concentration and its basis are compared separately. The
	// concentration of a delivery of the right type is `confirmed` only for a ready mixture documented with the same basis and
	// value, `deviating` for another value on that basis, `concentrate` (to be mixed) or `unverified` (no or another basis, no
	// form maintained); nothing is converted and no fill volume or frost protection is derived.
	public static function fluid(string $variant, ?array $supply, array $medium): array
	{
		$fluid = ['variant' => $variant, 'design' => $medium['mixture'], 'match' => $variant === $medium['mixture']];
		if(!$fluid['match']) return $fluid;
		$hundredths = static fn($value): ?int => is_numeric($value) ? (int)round((float)$value * 100) : null;
		$ready = ($supply['form'] ?? null) === 'ready';
		$concentration = match(true) {
			($supply['form'] ?? null) === 'concentrate' => 'concentrate',
			$ready && $supply['basis'] !== null && $supply['basis'] === ($medium['basis'] ?? null) && $hundredths($medium['percent'] ?? null) !== null
				=> $hundredths($supply['percent']) === $hundredths($medium['percent']) ? 'confirmed' : 'deviating',
			default => 'unverified',
		};
		return $fluid + ['concentration' => $concentration] + ($ready ? ['percent' => $supply['percent'], 'basis' => $supply['basis']] : [])
			+ ($hundredths($medium['percent'] ?? null) !== null ? ['design_percent' => rtrim(rtrim(number_format((float)$medium['percent'], 2, '.', ''), '0'), '.'), 'design_basis' => $medium['basis'] ?? null] : []);
	}

	// Display only: the pump variant of an option in the model's calculated hydraulic design (by its technical reference, or by
	// its code when none is maintained) and its fit to a stated pressure; a static recommendation that does not fit is dropped.
	public static function technical(array $offer, ?array $hydraulics): array
	{
		$pumps = [];
		foreach(($hydraulics['status'] ?? null) === 'calculated' ? ($hydraulics['pumps']['classes'] ?? []) : [] as $class) foreach($class['options'] as $pump) $pumps[$pump['option_code']] = $pump + ['class' => $class];
		$required = $hydraulics['pumps']['required_external_bar'] ?? null;
		foreach($offer['groups'] ?? [] as $g => $group) foreach($group['options'] as $o => $option) {
			$variant = $option['technical'] === null ? $option['code'] : ($option['technical']['kind'] === 'hydraulic_pump' ? ($option['technical']['variant'] ?? $option['code']) : null);
			$pump = $variant !== null ? ($pumps[$variant] ?? null) : null;
			if($pump === null) continue;
			$fit = $required === null ? null : ($pump['class']['pressure_class'] === $hydraulics['pumps']['suggested_class'] ? 'suggested' : ($pump['class']['available_pressure_bar'] < $required ? 'low' : 'higher'));
			$offer['groups'][$g]['options'][$o]['pump'] = ['pressure_class' => $pump['class']['pressure_class'], 'available_pressure_bar' => $pump['class']['available_pressure_bar'], 'arrangement' => $pump['arrangement'], 'speed_control' => $pump['speed_control'], 'fit' => $fit];
			if($fit === 'low') $offer['groups'][$g]['options'][$o]['recommended'] = false;
		}
		return $offer;
	}

	// Review points of the verified choice: one per feature (a version feature per requested variant) that a chosen option or
	// a content of a chosen package brings, with the titles of these options. Without maintained features there are none.
	public static function checks(array $offer): array
	{
		$checks = [];
		foreach($offer['groups'] ?? [] as $group) foreach($group['options'] as $option) {
			if(empty($option['selected']) && ($option['package'] ?? null) === null) continue;
			foreach($option['features'] ?? [] as $feature) {
				$id = $feature['kind'].':'.($feature['variant'] ?? '');
				$checks[$id] ??= ['feature' => $feature['kind']] + ($feature['variant'] !== null ? ['variant' => $feature['variant']] : []) + ['options' => []];
				if(!in_array($option['title'], $checks[$id]['options'], true) && count($checks[$id]['options']) < self::MAX_QUESTION_FIELDS) $checks[$id]['options'][] = $option['title'];
			}
		}
		return array_slice(array_values($checks), 0, self::MAX_CHECKS);
	}

	// Fields of the configured follow-up questions: [field => asked] for every question field, asked while one of its features
	// is part of the checks.
	public static function questionFields(array $equipment, array $checks): array
	{
		$active = array_column($checks, 'feature', 'feature'); $fields = [];
		foreach($equipment['questions'] ?? [] as $question) foreach($question['fields'] as $field) $fields[$field] = ($fields[$field] ?? false) || isset($active[$question['feature']]);
		return $fields;
	}

	// Checks with the answers given to their questions (field names) and the questions left open (labels as configured).
	public static function answered(array $checks, array $equipment, array $definitions, array $values): array
	{
		$fields = [];
		foreach($equipment['questions'] ?? [] as $question) $fields[$question['feature']] = $question['fields'];
		foreach($checks as &$check) {
			$check['answered'] = $check['open'] = [];
			foreach($fields[$check['feature']] ?? [] as $field) {
				$value = $values[$field] ?? null;
				if(is_scalar($value) && trim((string)$value) !== '' && !(($definitions[$field]['type'] ?? '') === 'checkbox' && (string)$value === '0')) $check['answered'][] = $field;
				else $check['open'][] = mb_substr((string)($definitions[$field]['label'] ?? $field), 0, 255);
			}
		}
		return $checks;
	}

	// Documented choice for the inquiry evidence: what the visitor saw and chose, without descriptions or other options.
	// $checks (see answered()) are documented when features apply: a requested version and unanswered questions need review.
	public static function evidence(array $offer, array $checks = []): array
	{
		$selected = $included = $supplier = []; $reviews = []; $standard = 0;
		foreach($offer['groups'] as $group) {
			if($group['supplier']) $supplier[] = ['group' => $group['title']];
			foreach($group['options'] as $option) {
				$entry = ['group' => $group['title'], 'code' => $option['code'], 'title' => $option['title']];
				// Standard equipment replaced by a chosen alternative is not delivered; the alternative names it.
				if($option['status'] === 'included') { if(empty($option['replaced']) && ++$standard <= self::MAX_INCLUDED) $included[] = $entry; continue; }
				$entry = ['itemoptid' => $option['itemoptid'], 'key' => $option['key']] + $entry;
				if(!$option['selected'] && $option['package'] === null) continue;
				$status = $option['package'] !== null ? 'package' : $option['status'];
				$selected[] = $entry + ['status' => $status, 'quantity' => ($status === 'package' ? 1 : $option['quantity']).'.0000', 'uom' => $option['uom'], 'price' => $offer['prices_shown'] && $status === 'priced' ? self::amount($option['price']) : null,
					'currency' => $offer['prices_shown'] && $status === 'priced' ? $offer['currency'] : null] + ($status === 'package' ? ['package' => $option['package']] : []) + ($option['review'] ? ['review' => $option['review']] : [])
					+ array_filter(['delivery' => $option['delivery'] ?? null, 'recommended' => !empty($option['recommended']) ?: null, 'replaces' => $option['replaces'] ?? [], 'technical' => $option['technical'] ?? null, 'fluid' => $option['fluid'] ?? null, 'features' => $option['features'] ?? [], 'supply' => $option['supply'] ?? null]);
				if($status === 'on_request') $reviews['equipment_price_on_request'] = true;
				// A delivery of the right glycol type whose concentration is not confirmed is checked by sales.
				if(($option['fluid']['concentration'] ?? 'confirmed') !== 'confirmed') $reviews['equipment_fluid_review'] = true;
			}
		}
		if(array_filter($selected, static fn($entry): bool => $entry['status'] !== 'package')) $reviews['equipment_compatibility_unverified'] = true;
		if($supplier) $reviews['equipment_supplier_choice'] = true;
		$requirements = array_slice($offer['requirements'] ?? [], 0, self::MAX_REQUIREMENTS);
		if($requirements) $reviews['equipment_requirement_open'] = true;
		if(array_intersect(array_column($checks, 'feature'), Items_Service_OptionRules::VERSIONS)) $reviews['equipment_version_review'] = true;
		if(array_filter($checks, static fn(array $check): bool => !empty($check['open']))) $reviews['equipment_details_open'] = true;
		return ['version' => 1, 'policy' => self::POLICY, 'offer_sha256' => $offer['digest'], 'machine' => $offer['machine'], 'prices_shown' => $offer['prices_shown'],
			'base' => $offer['base'], 'selected' => $selected, 'supplier' => $supplier, 'included' => $included, 'included_complete' => $standard <= self::MAX_INCLUDED,
			'totals' => $offer['totals'], 'reviews' => array_keys($reviews)] + ($requirements ? ['requirements' => $requirements] : []) + ($checks ? ['checks' => array_slice($checks, 0, self::MAX_CHECKS)] : []);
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
