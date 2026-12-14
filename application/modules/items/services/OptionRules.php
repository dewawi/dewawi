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

	// Rules of the options of one item: every code must name an option of that item, and an option cannot include and
	// exclude the same option. Returns [row index => [field, reason, code]] for invalid rows.
	public static function check(array $options): array
	{
		$known = array_flip(array_filter(array_map(static fn(array $option): string => trim((string)($option['sku'] ?? '')), $options), 'strlen'));
		$errors = [];
		foreach($options as $index => $option) {
			$lists = [];
			foreach(self::RULES as $field) {
				// An invalid list is already reported by normalize().
				try { $lists[$field] = self::codes($option[$field] ?? '', $field === 'requires'); }
				catch(InvalidArgumentException $e) { continue 2; }
				foreach(array_merge([], ...$lists[$field]) as $code) if(!isset($known[$code])) { $errors[$index] = [$field, 'option_code_missing', $code]; continue 3; }
			}
			$both = array_intersect(array_merge([], ...$lists['includes']), array_merge([], ...$lists['excludes']));
			if($both) $errors[$index] = ['excludes', 'option_rule', reset($both)];
		}
		return $errors;
	}
}
