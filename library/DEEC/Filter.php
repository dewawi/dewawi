<?php

class DEEC_Filter
{
	public static function applyAll(array $values, array $schema, $locale = null): array
	{
		foreach ($schema as $field => $fmt) {
			if (!array_key_exists($field, $values)) continue;
			$values[$field] = self::applyOne($values[$field], $fmt, $locale);
		}
		return $values;
	}

	protected static function applyOne($value, array $fmt, $locale)
	{
		if ($value === null) return null;
		if (is_string($value) && trim($value) === '') return null;

		$type = $fmt['type'] ?? null;

		switch ($type) {
			case 'bool':
				return in_array((string)$value, ['1','on','true'], true) ? 1 : 0;

			case 'int':
				return is_numeric($value) ? (int)$value : null;

			case 'decimal':
				$precision = isset($fmt['precision']) ? (int)$fmt['precision'] : null;
				$n = self::parseDecimalLocale($value, $fmt['locale'] ?? $locale);
				if ($n === null) return null;
				if ($precision !== null) $n = round($n, $precision);
				if ((float)$n == 0.0 && empty($fmt['preserveZero'])) return null;
				return $n;

			case 'email':
				return self::email((string)$value);

			case 'html':
				return self::sanitizeHtml((string)$value, $fmt);

			case 'date':
				$dbPat = $fmt['pattern'] ?? 'Y-m-d';
				$uiPat = $fmt['displayPattern'] ?? null;
				return self::normalizeDate((string)$value, $dbPat, $uiPat);

			case 'datetime':
				return self::normalizeDateTime((string)$value);

			default:
				return is_string($value) ? trim($value) : $value;
		}
	}

	public static function isValidDecimal($value, $locale = null): bool
	{
		return self::parseDecimalLocale($value, $locale) !== null;
	}

	protected static function parseDecimalLocale($raw, $locale): ?float
	{
		if (is_int($raw) || is_float($raw)) return is_finite((float)$raw) ? (float)$raw : null;
		if (!is_string($raw)) return null;
		$s = preg_replace('~^[ \t\r\n\x{00A0}\x{202F}]+|[ \t\r\n\x{00A0}\x{202F}]+$~u', '', $raw);
		if ($s === null || $s === '') return null;
		$sign = '';
		if ($s[0] === '-' || $s[0] === '+') { $sign = $s[0]; $s = substr($s, 1); }

		// Missing/false locale means canonical, ungrouped machine input.
		if ($locale === null || $locale === false || $locale === '') {
			if (!preg_match('~^(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)$~D', $s)) return null;
		} else {
			$language = strtolower(explode('_', str_replace('-', '_', (string)$locale))[0]);
			if (!in_array($language, ['de', 'en'], true)) return null;
			$decimal = $language === 'de' ? ',' : '.';
			$group = $language === 'de' ? '.' : ',';
			$s = str_replace(["\u{00A0}", "\u{202F}"], ' ', $s);
			// A single boundary currency symbol is supported; other text is invalid.
			$s = preg_replace('~^\p{Sc} *| *\p{Sc}$~u', '', $s, 1);
			$integer = '(?:[0-9]+|[0-9]{1,3}(?:'.preg_quote($group, '~').'[0-9]{3})+|[0-9]{1,3}(?: [0-9]{3})+)';
			if (!preg_match('~^(?:'.$integer.'(?:'.preg_quote($decimal, '~').'[0-9]+)?|'.preg_quote($decimal, '~').'[0-9]+)$~D', $s)) return null;
			$s = str_replace([$group, ' '], '', $s);
			$s = str_replace($decimal, '.', $s);
		}
		$number = (float)($sign.$s);
		return is_finite($number) ? $number : null;
	}

	public static function email(string $value): ?string
	{
		$value = preg_replace('~^[\s\p{Z}]+|[\s\p{Z}]+$~u', '', $value);
		$value = preg_replace('~[\x{00AD}\x{200B}-\x{200F}\x{2028}\x{2029}\x{2060}-\x{206F}\x{FEFF}]~u', '', $value);
		$value = str_replace(['‐', '-', '‒', '–', '—', '−'], '-', $value);
		$value = preg_replace('~\s*@\s*~u', '@', $value);
		$value = preg_replace('~\s*\.\s*~u', '.', $value);
		$value = preg_replace('~^[\s\p{Z}]+|[\s\p{Z}]+$~u', '', $value);

		return $value === '' ? null : $value;
	}

	public static function isValidEmail($value): bool
	{
		$email = self::email((string)$value);

		if($email === null || substr_count($email, '@') !== 1) return false;

		list($local, $domain) = explode('@', $email, 2);

		if($local === '' || $domain === '') return false;

		if(preg_match('~[^\x00-\x7F]~', $domain)) {
			if(!function_exists('idn_to_ascii')) return false;

			if(defined('INTL_IDNA_VARIANT_UTS46')) {
				$domain = idn_to_ascii($domain, 0, INTL_IDNA_VARIANT_UTS46);
			} else {
				$domain = idn_to_ascii($domain);
			}

			if($domain === false) return false;
		}

		return filter_var($local.'@'.$domain, FILTER_VALIDATE_EMAIL) !== false;
	}

	protected static function sanitizeHtml(string $value, array $fmt): ?string
	{
		$value = trim($value);
		if ($value === '') return null;

		return DEEC_HtmlSanitizer::sanitize($value, $fmt);
	}

	public static function removeEmptyHeadings(string $html, int $level = 1): string
	{
		if ($level < 1 || $level > 6 || $html === '') return $html;

		return preg_replace_callback(
			'~<h' . $level . '\b[^>]*>(.*?)</h' . $level . '\s*>~isu',
			function ($match) {
				$text = html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
				$text = preg_replace('~[\s\p{Z}\x{00AD}\x{200B}-\x{200F}\x{2060}-\x{206F}\x{FEFF}]+~u', '', $text);
				return preg_match('~[\pL\pN]~u', $text) ? $match[0] : '';
			},
			$html
		);
	}

	protected static function normalizeDate(string $raw, string $dbPat, ?string $uiPat): ?string
	{
		$s = trim($raw);
		if ($s === '') return null;

		// wenn input schon db-like ist
		$dt = \DateTime::createFromFormat($dbPat, $s);
		if ($dt instanceof \DateTime && self::isDateParseValid()) return $dt->format($dbPat);

		if ($uiPat) {
			$dt = \DateTime::createFromFormat($uiPat, $s);
			if ($dt instanceof \DateTime && self::isDateParseValid()) return $dt->format($dbPat);
		}

		return null;
	}

	// Date and time as stored (Y-m-d H:i:s), from the stored value or the day of the date picker (d.m.Y, m/d/Y) with an
	// optional time; a day without time is its start. Null when invalid.
	protected static function normalizeDateTime(string $raw): ?string
	{
		foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'd.m.Y H:i:s', 'd.m.Y H:i', 'd.m.Y', 'm/d/Y H:i:s', 'm/d/Y H:i', 'm/d/Y'] as $pattern) {
			$dt = \DateTime::createFromFormat('!' . $pattern, trim($raw));
			if ($dt instanceof \DateTime && self::isDateParseValid()) return $dt->format('Y-m-d H:i:s');
		}

		return null;
	}

	protected static function isDateParseValid(): bool
	{
		$errors = \DateTime::getLastErrors();
		return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
	}

	public static function slug(string $value): string
	{
		$value = strtr($value, [
			'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ẞ' => 'Ss',
			'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
		]);
		$value = preg_replace('~[^\pL\d]+~u', '-', $value);
		$value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
		$value = preg_replace('~[^a-zA-Z0-9]+~', '-', (string)$value);
		return strtolower(trim((string)$value, '-'));
	}
}
