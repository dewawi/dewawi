<?php

// The controlled units of numeric technical attributes (PD-02 P2), registered here and extended by code review only:
// each code has a quantity, a symbol and its factor to the first (base) unit of the quantity. A value converts only
// within its quantity; °C and K are different quantities, and a sound level is logarithmic and never converted.
// itematr.uom stays the free display text; unitcode names the unit a number is stored in.
class Items_Service_AttributeUnits
{
	public const UNITS = [
		'count' => ['count', '', null],
		'ratio' => ['ratio', '', null],
		'percent' => ['percent', '%', null],
		'W' => ['power', 'W', '1'],
		'kW' => ['power', 'kW', '1000'],
		'kWh' => ['energy', 'kWh', null],
		'degC' => ['temperature', '°C', null],
		'K' => ['temperature_difference', 'K', null],
		'Pa' => ['pressure', 'Pa', '1'],
		'kPa' => ['pressure', 'kPa', '1000'],
		'bar' => ['pressure', 'bar', '100000'],
		'm3_h' => ['volume_flow', 'm³/h', '1'],
		'l_s' => ['volume_flow', 'l/s', '3.6'],
		'l_min' => ['volume_flow', 'l/min', '0.06'],
		'kg_h' => ['mass_flow', 'kg/h', '1'],
		'kg_s' => ['mass_flow', 'kg/s', '3600'],
		'kg' => ['mass', 'kg', '1'],
		'g' => ['mass', 'g', '0.001'],
		'mm' => ['length', 'mm', '1'],
		'm' => ['length', 'm', '1000'],
		'm2' => ['area', 'm²', null],
		'l' => ['volume', 'l', '1'],
		'm3' => ['volume', 'm³', '1000'],
		'V' => ['voltage', 'V', null],
		'A' => ['current', 'A', null],
		'Hz' => ['frequency', 'Hz', null],
		'rpm' => ['speed', '1/min', null],
		'dBA' => ['sound_level', 'dB(A)', null],
	];

	// Units and signs of measures that free texts write next to a number but that are no unit of an attribute: lengths and
	// areas besides the catalog's, inch and pipe sizes (DN, NW), nominal pressure (PN) and the diameter sign. With the
	// symbols and codes of UNITS they decide measures(); the list is the same for every manufacturer.
	// The signs of TEXT_UNITS written before a number ("DN 25", "PN 16", "Ø 32").
	public const PREFIXES = ['DN', 'NW', 'PN', 'Ø', 'ø', '⌀'];

	public const TEXT_UNITS = ['cm', 'dm', 'km', 'µm', 'mm²', 'cm²', 'mm2', 'cm2', 'ml', 'cl', 'mbar', 'MPa', 'psi', 'kV', 'mV', 'mA', 'kVA', 'VA', 'Nm', 'kN', 'mm/s', 'm/s', '"', '″', "''", 'Zoll', 'zoll', 'inch',
		'DN', 'NW', 'PN', 'Ø', 'ø', '⌀'];

	// Display texts that never name a unit by themselves: K is a temperature difference in the catalog, but a free text
	// "K" may mean an absolute temperature.
	private const AMBIGUOUS = ['K'];
	// Notations of a unit without symbol that manufacturers write, such as the ratio of a COP in "COP [W/W]".
	private const ALIASES = ['W/W' => 'ratio', 'kW/kW' => 'ratio'];

	// The code a free display text names without doubt (PD-02 P2 suggestion, Q3 column heads): the code itself or the
	// symbol of exactly one unit, with digits for ² and ³ and with or without one pair of enclosing brackets, compared
	// exactly (case matters: KW is no kW). Anything else, an empty text included, names no unit; nothing is guessed.
	public static function fromText(string $text): ?string
	{
		$text = trim((string)preg_replace('/\s+/u', ' ', $text));
		if(preg_match('/^\[(.+)\]$/u', $text, $match) || preg_match('/^\((.+)\)$/u', $text, $match)) $text = trim($match[1]);
		if($text === '' || in_array($text, self::AMBIGUOUS, true)) return null;
		if(isset(self::ALIASES[$text])) return self::ALIASES[$text];
		$plain = static fn(string $value): string => strtr($value, ['²' => '2', '³' => '3', ' ' => '']);
		$found = [];
		foreach(self::UNITS as $code => [, $symbol]) {
			if($text === $code || ($symbol !== '' && $plain($text) === $plain($symbol))) $found[$code] = true;
		}
		return count($found) === 1 ? (string)array_key_first($found) : null;
	}

	/**
	 * Which of the words of a free text (split at spaces, as written) belong to a measure, by index: a number with a unit
	 * after or before it ("25 mm", "DN 25", "Ø 25"; a unit before only if it is a sign written before numbers, PREFIXES, or
	 * follows no number itself: in "230 V 0126" the V is the unit of 230, not of 0126, DAT on P-D3) or joined to it ("25mm", "DN25", "2,5mm²", "3/4\""), a dimension ("25x2"),
	 * a fraction of an inch ("3/4", "1 1/4\""), a decimal number ("2,5") and a range with a unit ("25–32 mm"). A unit is a
	 * symbol or code of UNITS (fromText(), so not K) or one of TEXT_UNITS. A measure is never a model name (P-D3); a number
	 * alone is none.
	 */
	public static function measures(array $words): array
	{
		$number = '\d+(?:[.,]\d+)?';
		$unit = static fn(string $word): bool => $word !== '' && (in_array($word, self::TEXT_UNITS, true) || self::fromText($word) !== null);
		$fraction = static fn(string $word): bool => (bool)preg_match('/^(\d{1,2})\/(2|4|8|16|32|64)(?:"|″|\'\')?$/uD', $word, $match) && (int)$match[1] < (int)$match[2];
		$bare = static fn(string $word): bool => (bool)preg_match('/^'.$number.'(?:\s*[-–—]\s*'.$number.')?$/uD', $word);
		$measures = [];
		foreach(array_values($words) as $index => $word) {
			$joined = preg_match('/^('.$number.'(?:[-–—]'.$number.')?)(\D.*)$/uD', $word, $after) && $unit($after[2]) || preg_match('/^(\D+?)\s*('.$number.')$/uD', $word, $before) && $unit($before[1]);
			$shaped = preg_match('/^'.$number.'(?:[x×*]'.$number.')+(?:\D.*)?$/uD', $word) || $fraction($word) || preg_match('/^\d+[.,]\d+$/D', $word);
			$previous = (string)($words[$index - 1] ?? '');
			$taken = $bare((string)($words[$index - 2] ?? '')) || $fraction((string)($words[$index - 2] ?? ''));
			$beside = $bare($word) && ($unit($previous) && (in_array($previous, self::PREFIXES, true) || !$taken) || $unit((string)($words[$index + 1] ?? '')) || $fraction((string)($words[$index + 1] ?? '')));
			if($joined || $shaped || $beside) $measures[$index] = true;
		}
		return $measures;
	}

	public static function known(?string $code): bool
	{
		return $code !== null && isset(self::UNITS[$code]);
	}

	public static function quantity(string $code): string
	{
		return self::unit($code)[0];
	}

	public static function symbol(string $code): string
	{
		return self::unit($code)[1];
	}

	// The codes of a quantity, base unit first.
	public static function codes(string $quantity): array
	{
		return array_keys(array_filter(self::UNITS, static fn(array $unit): bool => $unit[0] === $quantity));
	}

	public static function convertible(string $from, string $to): bool
	{
		return $from === $to || (self::quantity($from) === self::quantity($to) && self::unit($from)[2] !== null && self::unit($to)[2] !== null);
	}

	// A stored number (canonical, see Items_Service_AttributeIdentity) in another unit of its quantity, canonical again and
	// rounded to 12 significant digits; anything else is refused, never guessed.
	public static function convert(string $value, string $from, string $to): string
	{
		if(!preg_match(Items_Service_AttributeIdentity::NUMBER, $value)) throw new InvalidArgumentException('Not a stored number: ' . $value);
		if(!self::convertible($from, $to)) throw new DomainException('ITEMS_ATTRIBUTE_UNIT_NOT_CONVERTIBLE');
		if($from === $to) return $value;
		$result = (float)$value * (float)self::unit($from)[2] / (float)self::unit($to)[2];
		$text = rtrim(rtrim(sprintf('%.12F', (float)sprintf('%.12G', $result)), '0'), '.');
		return $text === '-0' ? '0' : $text;
	}

	private static function unit(string $code): array
	{
		if(!isset(self::UNITS[$code])) throw new DomainException('ITEMS_ATTRIBUTE_INVALID_UNIT');
		return self::UNITS[$code];
	}
}
