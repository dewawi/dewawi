<?php

// Generic data of an item option beyond price and unit, maintained with the option import (CSV/Excel) and read by product
// selections: delivery mode, technical alternatives group, recommendation, a registered technical reference and the codes of
// options of the same item that the option includes (package), excludes or requires. Rules name option codes (SKUs), never
// row IDs, so they survive re-imports. Nothing here is derived from titles or codes, and nothing is manufacturer specific.
class Items_Service_OptionRules
{
	public const FIELDS = ['deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'];
	public const DELIVERY = ['factory', 'accessory', 'service'];
	// Registered technical references (kind[:variant]); the variant defaults to the option code. An option carries at most one
	// of these calculation references.
	// fluid_supply:<mixture> names the medium a delivery contains (Items_Service_FluidCorrection::MIXTURES); it is compared
	// with the design medium and never used as a pump.
	public const REFERENCES = ['hydraulic_pump', 'fluid_supply'];
	// Registered technical features beside it (several per option, each kind once, e.g. "hydraulic_pump:P3; winter"):
	// winter operation, piping/installation, on-site service, and versions that differ from the calculated base unit
	// (refrigerant:<name>, water-cooled condenser, remote condenser). Product selections derive follow-up questions and review
	// points from them; nothing here changes a calculation, price or permissibility.
	public const FEATURES = ['winter', 'piping', 'service', 'refrigerant', 'water_cooled', 'remote_condenser'];
	// Features that request another version than the calculated base unit; `refrigerant` needs its refrigerant as variant.
	public const VERSIONS = ['refrigerant', 'water_cooled', 'remote_condenser'];
	// Supply data of a delivery: a ready mixture with its documented concentration (fluid_ready:<percent>[/mass|/volume];
	// without basis the concentration stays unconfirmed) or a concentrate (fluid_concentrate), both beside fluid_supply; the
	// content of one container (pack:<amount>l|kg), to which the option price applies; and whether several identical containers
	// may be requested (quantity, only with pack, never for packages or pumps).
	public const SUPPLY = ['fluid_ready', 'fluid_concentrate', 'pack', 'quantity'];
	public const BASES = ['mass' => 'mass_fraction', 'volume' => 'volume_fraction'];
	private const MAX_REFERENCES = 8;
	private const MAX_LENGTH = 255;
	public const RULES = ['includes', 'excludes', 'requires'];
	private const MAX_CODES = 50;

	// Codes of a rule field: entries separated by ";" (or line breaks); in `requires` an entry may list alternatives with
	// "|" ("P2|P3; FRS" = P2 or P3, and FRS). Returns a list of alternatives per entry; throws on an empty code.
	public static function codes($value, bool $alternatives = false): array
	{
		$value = trim((string)$value);
		if($value === '') return [];
		$result = [];
		foreach(preg_split('/\s*[;\r\n]+\s*/u', $value) as $entry) {
			if($entry === '') continue;
			$codes = $alternatives ? array_map('trim', explode('|', $entry)) : [trim($entry)];
			if(in_array('', $codes, true)) throw new InvalidArgumentException('Empty option code');
			$result[implode('|', $codes)] = array_values(array_unique($codes));
		}
		if(count($result) > self::MAX_CODES) throw new InvalidArgumentException('Too many option codes');
		return array_values($result);
	}

	// ['kind' => ..., 'variant' => ...|null] of the calculation reference of a technical reference list, null without one;
	// throws on an invalid list.
	public static function reference($value): ?array
	{
		return array_values(array_filter(self::references($value), static fn(array $entry): bool => in_array($entry['kind'], self::REFERENCES, true)))[0] ?? null;
	}

	// Registered features of a technical reference list, in their maintained order; throws on an invalid list.
	public static function features($value): array
	{
		return array_values(array_filter(self::references($value), static fn(array $entry): bool => in_array($entry['kind'], self::FEATURES, true)));
	}

	// All entries of a technical reference list ("kind[:variant]" separated by ";" or line breaks): registered kinds only,
	// each kind once, at most one calculation reference; throws on anything else.
	public static function references($value): array
	{
		$value = trim((string)$value);
		if($value === '') return [];
		$entries = [];
		foreach(preg_split('/\s*[;\r\n]+\s*/u', $value) as $entry) {
			if($entry === '') continue;
			if(!preg_match('/^([a-z_]+)(?::([A-Za-z0-9][A-Za-z0-9._\/-]{0,63}))?$/D', $entry, $match) || !in_array($match[1], array_merge(self::REFERENCES, self::FEATURES, self::SUPPLY), true) || isset($entries[$match[1]])) throw new InvalidArgumentException('Unknown technical reference');
			$variant = ($match[2] ?? '') !== '' ? $match[2] : null;
			if($match[1] === 'fluid_supply' && !in_array($variant ?? '', Items_Service_FluidCorrection::MIXTURES, true)) throw new InvalidArgumentException('Unknown fluid supply medium');
			if(in_array($match[1], self::FEATURES, true) && ($match[1] === 'refrigerant' ? !preg_match('/^R-?[0-9]{2,4}[A-Za-z]{0,2}$/D', $variant ?? '') : $variant !== null)) throw new InvalidArgumentException('Invalid feature variant');
			$valid = match($match[1]) {
				'fluid_ready' => (bool)preg_match('/^(?:100|[1-9][0-9]?(?:\.[0-9]{1,2})?|0\.[0-9]{1,2})(?:\/(?:mass|volume))?$/D', $variant ?? '') && (float)$variant > 0,
				'pack' => (bool)preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,3})?(?:l|kg)$/D', $variant ?? '') && (float)$variant > 0,
				'fluid_concentrate', 'quantity' => $variant === null,
				default => true,
			};
			if(!$valid) throw new InvalidArgumentException('Invalid supply data');
			$entries[$match[1]] = ['kind' => $match[1], 'variant' => $variant];
		}
		if(count($entries) > self::MAX_REFERENCES || count(array_intersect(array_keys($entries), self::REFERENCES)) > 1) throw new InvalidArgumentException('Unknown technical reference');
		// A mixture form needs the delivered medium and is either ready or a concentrate; a quantity needs the container content
		// and is no pump.
		if((isset($entries['fluid_ready']) || isset($entries['fluid_concentrate'])) && (!isset($entries['fluid_supply']) || isset($entries['fluid_ready'], $entries['fluid_concentrate']))
			|| isset($entries['quantity']) && (!isset($entries['pack']) || isset($entries['hydraulic_pump']))) throw new InvalidArgumentException('Contradictory supply data');
		return array_values($entries);
	}

	// Supply data of a technical reference list (see SUPPLY), null without any; throws on an invalid list.
	// ['form' => 'ready'|'concentrate'|null, 'percent' => '30'|null, 'basis' => 'mass_fraction'|'volume_fraction'|null,
	//  'pack' => ['amount' => '20', 'unit' => 'l']|null, 'quantity' => bool]
	public static function supply($value): ?array
	{
		$entries = array_column(self::references($value), 'variant', 'kind');
		if(!array_intersect_key($entries, array_flip(self::SUPPLY))) return null;
		[$percent, $basis] = array_pad(explode('/', (string)($entries['fluid_ready'] ?? '')), 2, null);
		preg_match('/^([0-9.]+)(l|kg)$/D', (string)($entries['pack'] ?? ''), $pack);
		return ['form' => array_key_exists('fluid_ready', $entries) ? 'ready' : (array_key_exists('fluid_concentrate', $entries) ? 'concentrate' : null),
			'percent' => $percent !== '' && $percent !== null ? $percent : null, 'basis' => self::BASES[$basis] ?? null,
			'pack' => $pack ? ['amount' => $pack[1], 'unit' => $pack[2]] : null, 'quantity' => array_key_exists('quantity', $entries)];
	}

	// Normalized option data of one import row (only the fields present); an invalid value names its field.
	public static function normalize(array $data, int $line): array
	{
		$fail = static fn(string $field, string $reason) => throw new Items_Service_ImportValueError('CSV row '.$line.': invalid '.$field, $reason, $field);
		if(array_key_exists('deliverymode', $data)) {
			$mode = strtolower(trim((string)$data['deliverymode']));
			if($mode !== '' && !in_array($mode, self::DELIVERY, true)) $fail('deliverymode', 'option_delivery');
			$data['deliverymode'] = $mode !== '' ? $mode : null;
		}
		if(array_key_exists('configgroup', $data)) $data['configgroup'] = trim((string)$data['configgroup']) !== '' ? trim((string)$data['configgroup']) : null;
		if(array_key_exists('technicalref', $data)) {
			try { $data['technicalref'] = implode('; ', array_map(static fn(array $entry): string => $entry['kind'].($entry['variant'] !== null ? ':'.$entry['variant'] : ''), self::references($data['technicalref']))) ?: null; }
			catch(InvalidArgumentException $e) { $fail('technicalref', 'option_reference'); }
			// Stored whole or not at all (the column holds 255 characters).
			if(mb_strlen((string)$data['technicalref']) > self::MAX_LENGTH) $fail('technicalref', 'option_reference');
		}
		foreach(self::RULES as $field) if(array_key_exists($field, $data)) {
			try { $codes = self::codes($data[$field], $field === 'requires'); }
			catch(InvalidArgumentException $e) { $fail($field, 'option_rule'); }
			if(in_array(trim((string)($data['sku'] ?? '')), array_merge([], ...$codes), true)) $fail($field, 'option_rule');
			$data[$field] = $codes ? implode('; ', array_map(static fn(array $entry): string => implode('|', $entry), $codes)) : null;
		}
		return $data;
	}

	// Rules of the complete option list of one item. Every code must name exactly one option of the item; a package cannot
	// contain packages (so includes have no cycles); and no option may force a combination that cannot be chosen: options it
	// includes or requires without alternatives (also transitively) must neither exclude each other nor share an alternatives
	// group, and a requirement needs at least one alternative that remains choosable. Mutual requirements are allowed: they
	// are met together. Returns [row index => [field, reason, code]] for invalid rows.
	public static function check(array $options): array
	{
		$codes = $lists = $errors = [];
		foreach($options as $index => $option) if(($code = trim((string)($option['sku'] ?? ''))) !== '') $codes[$code][] = $index;
		foreach($options as $index => $option) {
			// An invalid list is already reported by normalize().
			try { foreach(self::RULES as $field) $lists[$index][$field] = self::codes($option[$field] ?? '', $field === 'requires'); }
			catch(InvalidArgumentException $e) { unset($lists[$index]); continue; }
			// Several containers are requested of a single delivery, never of a package (an invalid reference is reported already).
			try { $quantity = self::supply($option['technicalref'] ?? null)['quantity'] ?? false; } catch(InvalidArgumentException $e) { $quantity = false; }
			if($quantity && $lists[$index]['includes']) { $errors[$index] = ['technicalref', 'option_reference', trim((string)($option['sku'] ?? ''))]; continue; }
			foreach(self::RULES as $field) foreach(array_merge([], ...$lists[$index][$field]) as $code) {
				if(count($codes[$code] ?? []) !== 1) { $errors[$index] = [$field, isset($codes[$code]) ? 'option_code_ambiguous' : 'option_code_missing', $code]; continue 3; }
			}
			$both = array_intersect(array_merge([], ...$lists[$index]['includes']), array_merge([], ...$lists[$index]['excludes']));
			if($both) { $errors[$index] = ['excludes', 'option_rule', reset($both)]; continue; }
			foreach($lists[$index]['includes'] as [$code]) if(trim((string)($options[$codes[$code][0]]['includes'] ?? '')) !== '') { $errors[$index] = ['includes', 'option_package_nested', $code]; continue 2; }
			// A package that can be chosen cannot contain an option that is not available.
			if(self::priceStatus($option['price'] ?? null) !== 'unavailable') foreach($lists[$index]['includes'] as [$code]) if(self::priceStatus($options[$codes[$code][0]]['price'] ?? null) === 'unavailable') { $errors[$index] = ['includes', 'option_package_unavailable', $code]; continue 2; }
		}
		$at = static fn(string $code): int => $codes[$code][0];
		$group = static fn(int $index): string => trim((string)($options[$index]['configgroup'] ?? ''));
		$excluded = [];
		foreach($lists as $index => $list) if(!isset($errors[$index])) foreach($list['excludes'] as [$code]) { $excluded[$index][$at($code)] = true; $excluded[$at($code)][$index] = true; }
		foreach($lists as $index => $list) {
			if(isset($errors[$index])) continue;
			// Forced options with the field of the root rule that forces them; packages and their contents are one choice.
			$forced = [$index => null]; $queue = [$index]; $packaged = [];
			while($queue) {
				$current = array_shift($queue);
				if(!isset($lists[$current]) || isset($errors[$current]) && $current !== $index) continue;
				foreach(['includes', 'requires'] as $field) foreach($lists[$current][$field] as $entry) {
					if(count($entry) !== 1 || isset($forced[$other = $at($entry[0])])) continue;
					$forced[$other] = $forced[$current] ?? $field; $queue[] = $other;
					if($field === 'includes') $packaged[$current][$other] = true;
				}
			}
			$conflict = static function(int $a, int $b) use ($excluded, $group, $packaged): bool {
				if($a === $b || isset($packaged[$a][$b]) || isset($packaged[$b][$a])) return false;
				return isset($excluded[$a][$b]) || ($group($a) !== '' && $group($a) === $group($b));
			};
			$keys = array_keys($forced);
			foreach($keys as $i => $a) foreach(array_slice($keys, $i + 1) as $b) if($conflict($a, $b)) { $errors[$index] = [$forced[$b], 'option_rule_conflict', trim((string)$options[$b]['sku'])]; continue 3; }
			// A requirement with alternatives needs one that does not conflict with the forced options.
			foreach($keys as $a) foreach(isset($lists[$a]) ? $lists[$a]['requires'] : [] as $entry) {
				if(count($entry) < 2) continue;
				$open = array_filter($entry, static function(string $code) use ($keys, $at, $conflict): bool { foreach($keys as $b) if($conflict($at($code), $b)) return false; return true; });
				if(!$open) { $errors[$index] = ['requires', 'option_rule_conflict', implode('|', $entry)]; continue 3; }
			}
		}
		ksort($errors);
		return $errors;
	}

	// Price status of an option in a configuration. Only an explicit 0 is included (standard) equipment; -1 is on request,
	// -2 not available; an empty, missing or otherwise invalid price is open, never free.
	public static function priceStatus($price): string
	{
		if($price === null || $price === '' || !is_numeric($price)) return 'missing';
		$value = (float)$price;
		return match(true) { $value == 0.0 => 'included', $value == -1.0 => 'on_request', $value == -2.0 => 'unavailable', $value < 0 => 'invalid', default => 'priced' };
	}

	// Packages that cannot be chosen, [code => content code]: a content that is missing, ambiguous or not available
	// (standard equipment is a valid content; a content on request does not block a priced package).
	public static function blockedPackages(array $options): array
	{
		$codes = $blocked = [];
		foreach($options as $option) if(($code = trim((string)($option['sku'] ?? ''))) !== '') $codes[$code][] = $option;
		foreach($codes as $code => $rows) {
			if(count($rows) !== 1) continue;
			try { $contents = self::codes($rows[0]['includes'] ?? ''); }
			catch(InvalidArgumentException $e) { $blocked[$code] = ''; continue; }
			foreach($contents as [$content]) if(count($codes[$content] ?? []) !== 1 || self::priceStatus($codes[$content][0]['price'] ?? null) === 'unavailable') { $blocked[$code] = $content; break; }
		}
		return $blocked;
	}

	// Configuration of the options chosen for one main position ($chosen: [key => option code], one entry per sub-position,
	// in their order). Codes that do not name exactly one option of the item are not part of it. Returns
	// - conflicts: [key => ['reason' => ..., 'code' => ..., 'other' => chosen code or null, 'via' => conflicting code]] for
	//   the later of two entries: alternatives (same alternatives group), exclusions, contents chosen again, duplicates of
	//   rule-bound options, unavailable options and blocked packages; packages count with their contents;
	// - missing: [['key' => ..., 'code' => ..., 'requires' => [alternatives]]] requirements of chosen options and package
	//   contents that neither a chosen option, a package content nor standard equipment meets;
	// - contents: [content code => package code] and options: [code => option] of the resolved entries.
	public static function configuration(array $options, array $chosen): array
	{
		$byCode = $rules = [];
		foreach($options as $option) if(($code = trim((string)($option['sku'] ?? ''))) !== '') $byCode[$code][] = $option;
		$byCode = array_map(static fn(array $rows): array => $rows[0], array_filter($byCode, static fn(array $rows): bool => count($rows) === 1));
		foreach($byCode as $code => $option) {
			try { $rules[$code] = ['includes' => array_merge([], ...self::codes($option['includes'] ?? '')), 'excludes' => array_merge([], ...self::codes($option['excludes'] ?? '')), 'requires' => self::codes($option['requires'] ?? '', true)]; }
			catch(InvalidArgumentException $e) { $rules[$code] = ['includes' => [], 'excludes' => [], 'requires' => []]; }
			$rules[$code]['includes'] = array_values(array_filter($rules[$code]['includes'], static fn(string $content): bool => isset($byCode[$content])));
		}
		$excluded = static fn(string $a, string $b): bool => in_array($b, $rules[$a]['excludes'] ?? [], true) || in_array($a, $rules[$b]['excludes'] ?? [], true);
		$group = static fn(string $code): string => trim((string)($byCode[$code]['configgroup'] ?? ''));
		$blocked = self::blockedPackages($options);
		$entries = array_filter(array_map(static fn($code): string => trim((string)$code), $chosen), static fn(string $code): bool => isset($byCode[$code]));
		$conflicts = $missing = $contents = $seen = [];
		foreach($entries as $key => $code) {
			$members = array_merge([$code], $rules[$code]['includes']);
			$conflict = null;
			if(self::priceStatus($byCode[$code]['price'] ?? null) === 'unavailable') $conflict = ['reason' => 'unavailable', 'other' => null, 'via' => $code];
			elseif(isset($blocked[$code])) $conflict = ['reason' => 'package_incomplete', 'other' => null, 'via' => $blocked[$code]];
			else foreach($seen as $other => $otherMembers) {
				if($other === $code) {
					if($group($code) !== '' || $rules[$code]['includes'] || isset($contents[$code])) { $conflict = ['reason' => 'duplicate', 'other' => $other, 'via' => $code]; break; }
					continue;
				}
				if(array_intersect($members, $otherMembers)) { $conflict = ['reason' => 'contained', 'other' => $other, 'via' => array_values(array_intersect($members, $otherMembers))[0]]; break; }
				foreach($members as $a) foreach($otherMembers as $b) {
					if($excluded($a, $b)) { $conflict = ['reason' => 'excluded', 'other' => $other, 'via' => $a, 'with' => $b]; break 3; }
					if($group($a) !== '' && $group($a) === $group($b)) { $conflict = ['reason' => 'alternative', 'other' => $other, 'via' => $a, 'with' => $b, 'group' => $group($a)]; break 3; }
				}
			}
			if($conflict) { $conflicts[$key] = ['code' => $code] + $conflict; continue; }
			$seen[$code] = $members;
			foreach($rules[$code]['includes'] as $content) $contents[$content] = $code;
		}
		$present = array_fill_keys(array_merge(array_keys($seen), array_keys($contents)), true);
		foreach($byCode as $code => $option) if(self::priceStatus($option['price'] ?? null) === 'included') $present[$code] = true;
		foreach($entries as $key => $code) {
			if(isset($conflicts[$key])) continue;
			foreach(array_merge([$code], $rules[$code]['includes']) as $member) foreach($rules[$member]['requires'] ?? [] as $alternatives) {
				if(!array_filter($alternatives, static fn(string $required): bool => isset($present[$required]))) $missing[] = ['key' => $key, 'code' => $member, 'requires' => $alternatives];
			}
		}
		return ['conflicts' => $conflicts, 'missing' => $missing, 'contents' => $contents, 'options' => $byCode];
	}
}
