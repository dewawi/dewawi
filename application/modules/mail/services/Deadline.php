<?php

/**
 * The day a deadline names, read from its own words (as the AI took them over from a message) relative to the time of
 * that message in the tenant time zone: "heute", "morgen", "übermorgen", a weekday ("bis Freitag": the next such day after
 * the message), a date with or without year, or a day and a month name (German and English). Only one unambiguous day
 * counts: no day, several different days, vague periods ("Ende der Woche", "KW 52", "zeitnah"), "nächsten Freitag", the
 * weekday of the message itself, a date without year before the message, and words that name a start rather than a
 * deadline ("nicht vor", "ab", "frühestens") give none; the hint then shows the words with the date of the message and a
 * person confirms the day. Nothing is guessed.
 */
class Mail_Service_Deadline
{
	private const WEEKDAYS = ['montag' => 1, 'dienstag' => 2, 'mittwoch' => 3, 'donnerstag' => 4, 'freitag' => 5, 'samstag' => 6, 'sonnabend' => 6, 'sonntag' => 7,
		'monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7];
	private const MONTHS = ['januar' => 1, 'jänner' => 1, 'februar' => 2, 'märz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9,
		'oktober' => 10, 'november' => 11, 'dezember' => 12, 'january' => 1, 'february' => 2, 'march' => 3, 'may' => 5, 'june' => 6, 'july' => 7, 'october' => 10, 'december' => 12];
	// Words that name a start, a period or no day at all.
	private const VAGUE = '/\b(?:nicht\s+vor|ab|nach|frühestens|vor|not\s+before|from|after|earliest|before|nächst\w*|übernächst\w*|kommend\w*|next|following|woche\w*|kw|kalenderwoche|week\w*|monat\w*|month\w*|ende|anfang|mitte|end|beginning|middle|zeitnah|bald|asap|soon|möglichst|quartal|quarter|jahresende)\b/u';

	/** The day (Y-m-d) the words name, or null when they name none unambiguously. */
	public static function resolve(string $words, string $receivedUtc, DateTimeZone $zone): ?string
	{
		$text = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $words) ?? ''), 'UTF-8');
		if ($text === '' || preg_match(self::VAGUE, $text)) return null;
		$received = (new DateTimeImmutable($receivedUtc, new DateTimeZone('UTC')))->setTimezone($zone)->setTime(0, 0);
		$days = [];
		// "heute Morgen" and "am Morgen" are times of a day, not tomorrow.
		if (preg_match('/\b(?:heute|today)\b/u', $text)) $days[] = $received;
		if (preg_match('/(?<!heute |am |jeden )\bmorgen\b|\btomorrow\b/u', $text)) $days[] = $received->modify('+1 day');
		if (preg_match('/\bübermorgen\b|\bday after tomorrow\b/u', $text)) $days[] = $received->modify('+2 days');
		foreach (self::WEEKDAYS as $name => $number) {
			if (!preg_match('/\b' . $name . '\b/u', $text)) continue;
			$ahead = ($number - (int)$received->format('N') + 7) % 7;
			if ($ahead === 0) return null;
			$days[] = $received->modify('+' . $ahead . ' days');
		}
		$explicit = [];
		if (preg_match_all('/(?<![\d.])(\d{4})-(\d{2})-(\d{2})(?!\d)/u', $text, $matches, PREG_SET_ORDER)) foreach ($matches as $match) $explicit[] = [(int)$match[3], (int)$match[2], (int)$match[1]];
		if (preg_match_all('/(?<![\d.])(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2}(?![\d]))?(?![\d.])/u', $text, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) $explicit[] = [(int)$match[1], (int)$match[2], isset($match[3]) && $match[3] !== '' ? (strlen($match[3]) === 2 ? 2000 + (int)$match[3] : (int)$match[3]) : null];
		}
		$months = implode('|', array_keys(self::MONTHS));
		if (preg_match_all('/(?<![\d.])(\d{1,2})\.?\s*(?:of\s+)?(' . $months . ')\b(?:,?\s+(\d{4}))?/u', $text, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) $explicit[] = [(int)$match[1], self::MONTHS[$match[2]], isset($match[3]) && $match[3] !== '' ? (int)$match[3] : null];
		}
		if (preg_match_all('/\b(' . $months . ')\s+(\d{1,2})(?:st|nd|rd|th)?\b(?:,?\s+(\d{4}))?/u', $text, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $match) $explicit[] = [(int)$match[2], self::MONTHS[$match[1]], isset($match[3]) && $match[3] !== '' ? (int)$match[3] : null];
		}
		foreach ($explicit as [$day, $month, $year]) {
			$guessed = $year === null;
			$year ??= (int)$received->format('Y');
			if (!checkdate($month, $day, $year)) return null;
			$date = $received->setDate($year, $month, $day);
			// Without a year a day before the message may mean this or next year.
			if ($guessed && $date < $received) return null;
			$days[] = $date;
		}
		$distinct = array_unique(array_map(static fn(DateTimeImmutable $day) => $day->format('Y-m-d'), $days));
		if (count($distinct) !== 1) return null;
		$day = reset($distinct);
		// A deadline before the message or more than a year after it is no deadline of this message.
		return $day >= $received->format('Y-m-d') && $day <= $received->modify('+1 year')->format('Y-m-d') ? $day : null;
	}
}
