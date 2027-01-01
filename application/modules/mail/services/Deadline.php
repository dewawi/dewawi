<?php

/**
 * The day a deadline names, read from its own words (as the AI took them over from a message) relative to the time of
 * that message in the tenant time zone: "heute", "morgen", "übermorgen", a weekday ("bis Freitag": the next such day after
 * the message), a date with or without year, or a day and a month name, in the languages of Mail_Service_Language. Only
 * one unambiguous day counts: no day, several different days, vague periods ("Ende der Woche", "KW 52", "zeitnah"),
 * "nächsten Freitag", the weekday of the message itself, and words that name a start rather than a deadline ("nicht vor",
 * "ab", "frühestens") give none; the hint then shows the words with the date of the message and a person confirms the day.
 * A day before the message is a deadline that had passed when it arrived (a reminder, a promised date) when it lies at most
 * NEAR days before it, otherwise none. A date without year names the nearer of its past and its coming day: the past one
 * within NEAR days ("bis 5.12." on 10 December), else this year's later one or the next year's within NEAR days ("bis
 * 5. Januar" on 29 December), otherwise none. Nothing else is guessed.
 */
class Mail_Service_Deadline
{
	/** Days before the message within which a passed day still counts, and after it within which a date without year before the message day counts in the next year. */
	private const NEAR = 92;

	private static ?DateTimeImmutable $reference = null;

	/**
	 * The time the inbox judges deadlines, follow-ups and waiting times by: now, or the reference time the real check of the
	 * mail sorting quality fixed on the command line (reference()), so each of its rounds is judged as of the same moment.
	 */
	public static function now(): DateTimeImmutable { return self::$reference ?? new DateTimeImmutable('now', new DateTimeZone('UTC')); }

	/**
	 * Fixes the time of now() for this process (tests/mail/quality/real.php), null for the real time again. Never in a web
	 * request: the inbox in the browser always runs on the real time. @throws LogicException outside the command line
	 */
	public static function reference(?DateTimeImmutable $at): void
	{
		if (PHP_SAPI !== 'cli') throw new LogicException('The reference time is for the command line only.');
		self::$reference = $at?->setTimezone(new DateTimeZone('UTC'));
	}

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
		$near = static fn(DateTimeImmutable $from, DateTimeImmutable $to): bool => (int)$from->diff($to)->days <= self::NEAR;
		foreach ($explicit as [$day, $month, $year]) {
			if ($year === null) {
				// Without a year: the past day within NEAR days when it is nearer than the coming one, else this year's later
				// day or the next year's within NEAR days.
				$before = sprintf('%02d-%02d', $month, $day) < $received->format('m-d');
				$past = (int)$received->format('Y') - ($before ? 0 : 1);
				$coming = $past + 1;
				$pastDate = checkdate($month, $day, $past) ? $received->setDate($past, $month, $day) : null;
				$comingDate = checkdate($month, $day, $coming) ? $received->setDate($coming, $month, $day) : null;
				if ($pastDate && $pastDate < $received && $near($pastDate, $received) && (!$comingDate || $pastDate->diff($received)->days < $received->diff($comingDate)->days)) $date = $pastDate;
				elseif (!$before && checkdate($month, $day, (int)$received->format('Y'))) $date = $received->setDate((int)$received->format('Y'), $month, $day);
				elseif ($before && $comingDate && $near($received, $comingDate)) $date = $comingDate;
				else return null;
			} else {
				if (!checkdate($month, $day, $year)) return null;
				$date = $received->setDate($year, $month, $day);
			}
			$days[] = $date;
		}
		$distinct = array_unique(array_map(static fn(DateTimeImmutable $day) => $day->format('Y-m-d'), $days));
		if (count($distinct) !== 1) return null;
		$day = reset($distinct);
		// A deadline more than NEAR days before the message or more than a year after it is no deadline of this message.
		return $day >= $received->modify('-' . self::NEAR . ' days')->format('Y-m-d') && $day <= $received->modify('+1 year')->format('Y-m-d') ? $day : null;
	}
}
