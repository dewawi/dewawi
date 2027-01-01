<?php

/**
 * Words of the languages DEWAWI reads in mail text, by language (German, English, Turkish): the days a deadline names
 * (Mail_Service_Deadline), the lines that end the sender's own text and the greetings a preview leaves out
 * (Mail_Service_Ai::own(), Mail_Model_Inbox::preview()). A language is added by adding its entry to each table; each entry
 * is a regular expression fragment, matched case-insensitively on whole words (Turkish words with one of the case endings
 * the language attaches, "cumaya", "yarına kadar", "sonunda", and nothing else: "pazarlama" is no "pazar", "sonucu" no
 * "sonu"; its dotless ı also as i, as text in capitals lowers it). Nothing here decides alone: the readers stay as strict
 * as before.
 */
final class Mail_Service_Language
{
	public const LANGUAGES = ['de', 'en', 'tr'];
	// The endings Turkish attaches to a word, optionally after an apostrophe: the possessive ("çeyreği", "haftası"), then a
	// case with its joining y or n ("cuma" + "ya", "Ocak'a", "sonu" + "nda"): dative and accusative, locative, ablative,
	// genitive and "-ki" ("yarınki"). A closed list: another continuation is another word ("pazarlama", "salıncak",
	// "bugünlerde", "sonucu").
	private const TR = "(?:['’]?(?:s?[ıiuü])?(?:[yn]?[aeıiuü]|n?[ıiuü]n|n?[dt][ae]n?|k[iü])?)";
	// The day of the message. "heute Morgen" is no tomorrow (TOMORROW).
	public const TODAY = ['de' => 'heute', 'en' => 'today', 'tr' => 'bugün' . self::TR];
	// The next day; "heute Morgen", "am Morgen" and "jeden Morgen" are times of a day.
	public const TOMORROW = ['de' => '(?<!heute |am |jeden )morgen', 'en' => '(?<!day after )tomorrow', 'tr' => 'yar[ıi]n(?!dan sonra)' . self::TR];
	public const AFTER_TOMORROW = ['de' => 'übermorgen', 'en' => 'day after tomorrow', 'tr' => '(?:öbür gün|yar[ıi]ndan sonra)' . self::TR];
	/** Weekdays (ISO number) by their pattern; one that begins another excludes it ("cuma", "cumartesi"). */
	public const WEEKDAYS = [
		'de' => ['montag' => 1, 'dienstag' => 2, 'mittwoch' => 3, 'donnerstag' => 4, 'freitag' => 5, 'samstag' => 6, 'sonnabend' => 6, 'sonntag' => 7],
		'en' => ['monday' => 1, 'tuesday' => 2, 'wednesday' => 3, 'thursday' => 4, 'friday' => 5, 'saturday' => 6, 'sunday' => 7],
		'tr' => ['pazartesi' . self::TR => 1, 'sal[ıi]' . self::TR => 2, 'çarşamba' . self::TR => 3, 'perşembe' . self::TR => 4, 'cuma(?!rtesi)' . self::TR => 5,
			'cumartesi' . self::TR => 6, 'pazar(?!tesi)' . self::TR => 7],
	];
	/** Months by their pattern; Turkish months with their softened stem ("ocağa", "aralığa"). */
	public const MONTHS = [
		'de' => ['januar' => 1, 'jänner' => 1, 'februar' => 2, 'märz' => 3, 'april' => 4, 'mai' => 5, 'juni' => 6, 'juli' => 7, 'august' => 8, 'september' => 9, 'oktober' => 10,
			'november' => 11, 'dezember' => 12],
		'en' => ['january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10,
			'november' => 11, 'december' => 12],
		'tr' => ['oca[kğ]' . self::TR => 1, 'şubat' . self::TR => 2, 'mart' . self::TR => 3, 'nisan' . self::TR => 4, 'may[ıi]s' . self::TR => 5, 'haziran' . self::TR => 6,
			'temmuz' . self::TR => 7, 'ağustos' . self::TR => 8, 'eylül' . self::TR => 9, 'ekim' . self::TR => 10, 'kas[ıi]m' . self::TR => 11, 'aral[ıi][kğ]' . self::TR => 12],
	];
	// Words that name a start, a period or no day at all: the deadline then names no day.
	public const VAGUE = [
		'de' => 'nicht\s+vor|ab|nach|frühestens|vor|nächst\w*|übernächst\w*|kommend\w*|woche\w*|kw|kalenderwoche|monat\w*|ende|anfang|mitte|zeitnah|bald|möglichst|quartal|jahresende',
		'en' => 'not\s+before|from|(?<!day )after|earliest|before|next|following|week\w*|month\w*|end|beginning|middle|asap|soon|quarter',
		'tr' => '(?!yar[ıi]ndan)\p{L}*(?:dan|den|tan|ten)\s+(?:önce|sonra|itibaren)|önce|itibaren|en\s+erken|gelecek|önümüzdeki|haftaya|hafta' . self::TR . '|ay|ay[ıi]n'
			. '|sonu' . self::TR . '|baş[ıi]' . self::TR . '|ortas[ıi]' . self::TR . '|yak[ıi]nda|en\s+k[ıi]sa\s+sürede|çeyre[kğ]' . self::TR,
	];
	// A period of minutes or hours after its number ("10 Minuten", "24h", "eine Stunde"): the validity of a link or code, no
	// deadline of ours once it ended (Mail_Model_Inbox::expired()). ONE stands for the number 1.
	public const MINUTES = ['de' => 'min(?:uten?)?', 'en' => 'min(?:utes?|s)?', 'tr' => 'dakika' . self::TR . '|dk'];
	public const HOURS = ['de' => 'stunden?|std|h', 'en' => 'hours?|hrs?|h', 'tr' => 'saat' . self::TR];
	public const ONE = ['de' => 'eine[mnrs]?', 'en' => 'an|one', 'tr' => 'bir'];
	// A closing formula on a line of its own (the signature follows it).
	public const CLOSING = [
		'de' => '(mit\s+)?(freundlichen|besten|herzlichen|lieben|viele|beste|schöne)\s+grü(ß|ss)(e|en)\b|(mfg|vg)\b',
		'en' => '(best|kind|warm)\s+regards\b|(regards|cheers)\b',
		'tr' => '(sayg[ıi]lar[ıi]mla|sayg[ıi]lar[ıi]m[ıi]zla|sayg[ıi]lar|selamlar|sevgilerimle|[iİ]yi\s+çal[ıi]şmalar)(?!\p{L})',
	];
	// A greeting on a line of its own: it says nothing about the matter.
	public const GREETING = [
		'de' => 'hallo|hi|hey|moin|servus|guten\s+(tag|morgen|abend)|sehr\s+geehrte[rs]?|liebe[rs]?',
		'en' => 'dear|hello|good\s+(morning|afternoon|evening)',
		'tr' => 'merhaba|selam|say[ıi]n|değerli|[iİ]yi\s+günler|günayd[ıi]n|[iİ]yi\s+akşamlar',
	];
	// The line that introduces quoted or forwarded history.
	public const SEPARATOR = [
		'de' => 'ursprüngliche nachricht|weitergeleitete nachricht|original-nachricht',
		'en' => 'original message|forwarded message',
		'tr' => '(orijinal|[iİ]letilen|yönlendirilen|özgün)\s+[iİ]leti',
	];
	// "Am … schrieb …:" and its likes: the line before a quote.
	public const WROTE = [
		'de' => '(am)\s.{4,200}(schrieb)\s*.{0,80}:',
		'en' => '(on)\s.{4,200}(wrote)\s*.{0,80}:',
		'tr' => '\S.{3,199}\btarihinde\b.{0,200}\byazd[ıi]\s*:',
	];
	// The header of a quoted message as mail programs write it: the sender, then on the next line the sending date.
	public const QUOTE_FROM = ['de' => 'von', 'en' => 'from', 'tr' => 'kimden|gönderen'];
	public const QUOTE_SENT = ['de' => 'gesendet|datum', 'en' => 'sent|date', 'tr' => 'gönderildi|gönderilme\s+tarihi|tarih'];
	// A notice about an account or its security: a password, a sign-in, a code or link to confirm it, two factors, access
	// nobody asked for. Lowered text (MariaDB lowers a Turkish İ to i); a word alone such as "Konto" or "Login" is none, as
	// a newsletter names it in its header. Only a doubt before tidying up (Mail_Model_Inbox::tidyDoubt()), never a decision.
	public const ACCOUNT = [
		'de' => 'passw(?:ort|örter)\p{L}*|kennw(?:ort|örter)\p{L}*|zugangsdaten|konto(?:sicherheit|zugriff|sperre|sperrung|übernahme)|konto\s+(?:gesperrt|gehackt)'
			. '|sicherheits(?:hinweis|warnung|meldung|benachrichtigung|code|abfrage)\p{L}*|anmelde(?:versuch|link|code|bestätigung|benachrichtigung)\p{L}*|neue\s+anmeldung'
			. '|(?:bestätigungs|verifizierungs|einmal|zugangs)(?:code|link)\p{L}*|zwei-?faktor\p{L}*|unbefugt\p{L}*|unberechtigt\p{L}*|verdächtig\p{L}*',
		'en' => 'passwords?|passcodes?|credentials|security\s+(?:alert|notice|notification|warning|code|check)s?|account\s+(?:security|access|locked|suspended|compromised|recovery)'
			. '|(?:sign|log)[- ]?in\s+(?:attempt|alert|link|code)s?|new\s+(?:sign|log)[- ]?in|verification\s+(?:code|link)s?|verify\s+your\s+(?:account|e-?mail|identity)'
			. '|one[- ]time\s+(?:code|password)s?|two[- ](?:factor|step)|unauthori[sz]ed|suspicious',
		'tr' => '[şs]ifre\p{L}*|parola\p{L}*|g[üu]venlik\s+(?:uyar[ıi]s[ıi]|bildirimi|kodu)|hesap\s+g[üu]venli[ğg]i|giri[şs]\s+(?:denemesi|ba[ğg]lant[ıi]s[ıi]|kodu)|yeni\s+giri[şs]'
			. '|do[ğg]rulama\s+(?:kodu|ba[ğg]lant[ıi]s[ıi])|tek\s+kullan[ıi]ml[ıi]k|iki\s+ad[ıi]ml[ıi]|yetkisiz|[şs][üu]pheli',
	];
	/**
	 * A security event of an account within ACCOUNT, never a code or link the reader asked for: a new sign-in or attempt,
	 * a security warning, a locked, taken-over or changed access, something unauthorized or suspicious. Such a notice is to
	 * check while unread, whatever the AI read (Mail_Model_Inbox::security()).
	 */
	public const SECURITY = [
		'de' => 'neue\s+anmeldung|anmeldeversuch\p{L}*|sicherheits(?:hinweis|warnung|meldung|benachrichtigung)\p{L}*|konto(?:sicherheit|zugriff|sperre|sperrung|übernahme)'
			. '|konto\s+(?:gesperrt|gehackt)|(?:passwort|kennwort)\p{L}*[^.!?\n]{0,40}\bgeändert|unbefugt\p{L}*|unberechtigt\p{L}*|verdächtig\p{L}*',
		'en' => 'new\s+(?:sign|log)[- ]?in|(?:sign|log)[- ]?in\s+(?:attempt|alert)s?|security\s+(?:alert|notice|notification|warning)s?'
			. '|account\s+(?:security|access|locked|suspended|compromised)|password[^.!?\n]{0,40}\bchanged|unauthori[sz]ed|suspicious',
		'tr' => 'yeni\s+giri[şs]|giri[şs]\s+denemesi|g[üu]venlik\s+(?:uyar[ıi]s[ıi]|bildirimi)|hesap\s+g[üu]venli[ğg]i|[şs]ifre\p{L}*[^.!?\n]{0,40}de[ğg]i[şs]tirildi|yetkisiz|[şs][üu]pheli',
	];
	/**
	 * A failure or standstill in the sender's own words: a verb or state ("ist ausgefallen", "steht still", "has failed",
	 * "arızalandı"), never the noun alone, which names a breakdown service, an invoice, an offer or a past case as well.
	 * A signal without AI (Mail_Model_Inbox::outage()). CLEARED: words that say it is over, gone or not urgent.
	 */
	public const FAILURE = [
		'de' => 'ausgefallen|f[äa]ll(?:t|en)\s+aus|steh(?:t|en)(?:\s+\p{L}+){0,2}\s+still|funktionier(?:t|en)\s+nicht|l[äa]uf(?:t|en)\s+nicht(?:\s+mehr)?|springt\s+nicht\s+an',
		'en' => '(?:has|have)\s+(?:failed|broken\s+down)|(?:is|are)\s+down|(?:not|stopped)\s+working|(?:come|came)\s+to\s+a\s+standstill|at\s+a\s+standstill',
		'tr' => 'ar[ıi]zaland[ıi]\p{L}*|durdu|[çc]al[ıi][şs]m[ıi]yor',
	];
	public const CLEARED = [
		'de' => 'behoben|erledigt|nicht\s+dringend|keine\s+st[öo]rung|kein\s+ausfall|wieder\s+in\s+betrieb',
		'en' => 'resolved|fixed|no\s+rush|not\s+urgent|no\s+(?:more\s+)?failure|back\s+(?:up|online)',
		'tr' => 'giderildi|acil\s+de[ğg]il|ar[ıi]za\s+yok|tamamland[ıi]|d[üu]zeldi',
	];

	/** The fragments of a table (of a table of named words: their patterns) as one alternation over all languages. */
	public static function any(array $table): string
	{
		$fragments = is_array(reset($table)) ? array_keys(self::named($table)) : array_values($table);
		return implode('|', array_map(static fn(string $fragment) => "(?:$fragment)", $fragments));
	}

	/** A pattern for a line that begins with a word of the table, with what comes before and after it. */
	public static function line(array $table, string $before = '', string $after = ''): string
	{
		static $patterns = [];
		return $patterns[serialize([$table, $before, $after])] ??= '/^\s*' . $before . '(?:' . self::any($table) . ')' . $after . '/iu';
	}

	/** The number of the named word (WEEKDAYS, MONTHS) the word is, or null. */
	public static function number(array $table, string $word): ?int
	{
		foreach (self::named($table) as $pattern => $number) if (preg_match('/^(?:' . $pattern . ')$/u', $word)) return $number;
		return null;
	}

	/** The entries of a table of named words (WEEKDAYS, MONTHS) over all languages. @return array<string, int> */
	public static function named(array $table): array
	{
		return array_merge(...array_values($table));
	}
}
