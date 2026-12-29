<?php

/**
 * The day a deadline names, read from its own words (as the AI took them over from a message) relative to the time of
 * that message in the tenant time zone: "heute", "morgen", "übermorgen", a weekday ("bis Freitag": the next such day after
 * the message), a date with or without year, or a day and a month name, in the languages of Mail_Service_Language. Only
 * one unambiguous day counts: no day, several different days, vague periods ("Ende der Woche", "KW 52", "zeitnah"),
 * "nächsten Freitag", the weekday of the message itself, and words that name a start rather than a deadline ("nicht vor",
 * "ab", "frühestens") give none; the hint then shows the words with the date of the message and a person confirms the day.
 * A date without year before the day of the message counts in the next year when that lies at most NEXT_YEAR days after
 * the message ("bis 5. Januar" on 29 December), otherwise it gives none too. Nothing else is guessed.
 */
class Mail_Service_Deadline
{
	/** Days after the message within which a date without year before the message day counts in the next year. */
	private const NEXT_YEAR = 92;

	/** The time zone of the tenant, in which a deadline counts. */
	public static function zone(Zend_Db_Adapter_Abstract $db, int $client): DateTimeZone
	{
		$name = (string)$db->fetchOne('SELECT timezone FROM config WHERE clientid = ? LIMIT 1', [$client]);
		return new DateTimeZone(in_array($name, timezone_identifiers_list(), true) ? $name : 'UTC');
	}

	/** The day (Y-m-d) the words name, or null when they name none unambiguously. */
	public static function resolve(string $words, string $receivedUtc, DateTimeZone $zone): ?string
	{
		$language = Mail_Service_Language::class;
		// Lowered "İ" keeps a combining dot ("i̇").
		$text = str_replace("\u{307}", '', mb_strtolower(trim(preg_replace('/\s+/u', ' ', $words) ?? ''), 'UTF-8'));
		$word = static fn(array $table) => '/\b(?:' . $language::any($table) . ')\b/u';
		if ($text === '' || preg_match($word($language::VAGUE), $text)) return null;
		$received = (new DateTimeImmutable($receivedUtc, new DateTimeZone('UTC')))->setTimezone($zone)->setTime(0, 0);
		$days = [];
		if (preg_match($word($language::TODAY), $text)) $days[] = $received;
		if (preg_match($word($language::TOMORROW), $text)) $days[] = $received->modify('+1 day');
		if (preg_match($word($language::AFTER_TOMORROW), $text)) $days[] = $received->modify('+2 days');
		foreach ($language::named($language::WEEKDAYS) as $name => $number) {
			if (!preg_match('/\b(?:' . $name . ')\b/u', $text)) continue;
			$ahead = ($number - (int)$received->format('N') + 7) % 7;
			if ($ahead === 0) return null;
			$days[] = $received->modify('+' . $ahead . ' days');
		}
		$explicit = [];
		if (preg_match_all('/(?<![\d.])(\d{4})-(\d{2})-(\d{2})(?!\d)/u', $text, $matches, PREG_SET_ORDER)) foreach ($matches as $match) $explicit[] = [(int)$match[3], (int)$match[2], (int)$match[1]];
		if (preg_match_all('/(?<![\d.])(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2}(?![\d]))?(?![\d.])/u', $text, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) $explicit[] = [(int)$match[1], (int)$match[2], isset($match[3]) && $match[3] !== '' ? (strlen($match[3]) === 2 ? 2000 + (int)$match[3] : (int)$match[3]) : null];
		}
		$months = $language::any($language::MONTHS);
		$month = static fn(string $name) => $language::number($language::MONTHS, $name);
		if (preg_match_all('/(?<![\d.])(\d{1,2})\.?\s*(?:of\s+)?(' . $months . ')\b(?:,?\s+(\d{4}))?/u', $text, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) $explicit[] = [(int)$match[1], $month($match[2]), isset($match[3]) && $match[3] !== '' ? (int)$match[3] : null];
		}
		if (preg_match_all('/\b(' . $months . ')\s+(\d{1,2})(?:st|nd|rd|th)?\b(?:,?\s+(\d{4}))?/u', $text, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) $explicit[] = [(int)$match[2], $month($match[1]), isset($match[3]) && $match[3] !== '' ? (int)$match[3] : null];
		}
		foreach ($explicit as [$day, $month, $year]) {
			// Without a year a day before the day of the message names the next year, if that is close enough.
			$next = $year === null && sprintf('%02d-%02d', $month, $day) < $received->format('m-d');
			$year ??= (int)$received->format('Y') + ($next ? 1 : 0);
			if (!checkdate($month, $day, $year)) return null;
			$date = $received->setDate($year, $month, $day);
			if ($next && $date > $received->modify('+' . self::NEXT_YEAR . ' days')) return null;
			$days[] = $date;
		}
		$distinct = array_unique(array_map(static fn(DateTimeImmutable $day) => $day->format('Y-m-d'), $days));
		if (count($distinct) !== 1) return null;
		$day = reset($distinct);
		// A deadline before the message or more than a year after it is no deadline of this message.
		return $day >= $received->format('Y-m-d') && $day <= $received->modify('+1 year')->format('Y-m-d') ? $day : null;
	}
}
