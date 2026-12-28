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
