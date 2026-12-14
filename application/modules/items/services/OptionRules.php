<?php

// Generic data of an item option beyond price and unit, maintained with the option import (CSV/Excel) and read by product
// selections: delivery mode, technical alternatives group, recommendation, a registered technical reference and the codes of
// options of the same item that the option includes (package), excludes or requires. Rules name option codes (SKUs), never
// row IDs, so they survive re-imports. Nothing here is derived from titles or codes, and nothing is manufacturer specific.
class Items_Service_OptionRules
{
	public const FIELDS = ['deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'];
	public const DELIVERY = ['factory', 'accessory', 'service'];
	// Registered technical references (kind[:variant]); the variant defaults to the option code.
	public const REFERENCES = ['hydraulic_pump'];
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

	// ['kind' => ..., 'variant' => ...|null] of a registered reference, null for an empty value; throws on anything else.
	public static function reference($value): ?array
	{
		$value = trim((string)$value);
		if($value === '') return null;
		if(!preg_match('/^([a-z_]+)(?::([A-Za-z0-9][A-Za-z0-9._\/-]{0,63}))?$/D', $value, $match) || !in_array($match[1], self::REFERENCES, true)) throw new InvalidArgumentException('Unknown technical reference');
		return ['kind' => $match[1], 'variant' => ($match[2] ?? '') !== '' ? $match[2] : null];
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
			try { $data['technicalref'] = self::reference($data['technicalref']) === null ? null : trim((string)$data['technicalref']); }
			catch(InvalidArgumentException $e) { $fail('technicalref', 'option_reference'); }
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
			foreach(self::RULES as $field) foreach(array_merge([], ...$lists[$index][$field]) as $code) {
				if(count($codes[$code] ?? []) !== 1) { $errors[$index] = [$field, isset($codes[$code]) ? 'option_code_ambiguous' : 'option_code_missing', $code]; continue 3; }
			}
			$both = array_intersect(array_merge([], ...$lists[$index]['includes']), array_merge([], ...$lists[$index]['excludes']));
			if($both) { $errors[$index] = ['excludes', 'option_rule', reset($both)]; continue; }
			foreach($lists[$index]['includes'] as [$code]) if(trim((string)($options[$codes[$code][0]]['includes'] ?? '')) !== '') { $errors[$index] = ['includes', 'option_package_nested', $code]; continue 2; }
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
}
