<?php
/**
 * The labelled synthetic corpus of the mail sorting quality measurement (docs/mail-quality.md). Each case is one message
 * with the result a person should see, fixed by the rules of that document before any measurement and never fitted to a
 * result. Synthetic only: senders under an invalid domain, no original messages.
 *
 * A case: mailbox (team: shared, own: personal), language, sender, subject, own text, hours before now, extra headers,
 * the AI answer of the stand-in (null: never checked), a decision people made (wait), the rule that sets its group and
 * the expected values (group, first, urgent, deadline, tidy). Every case with an AI answer also exists as a twin without
 * one (key "<case>-nohint"), with the same expectation.
 */
final class MailQualityCorpus
{
	public const DOMAIN = 'quality.invalid';
	public const GROUPS = ['due', 'urgent', 'reply', 'work', 'waiting', 'check', 'none'];
	public const FIRST = ['due', 'urgent', 'reply'];
	public const TIDY = ['news', 'auto', 'spam', 'none'];
	/**
	 * The cases of the real check with paid calls (docs/mail-quality.md, "Real check"), fixed before any call: 30 for
	 * calibration, whose results are read one by one to find causes, and 20 held back, of which round 1 reports only
	 * sums, so nothing is fitted to them. Each is checked once per round.
	 */
	public const REAL = [
		'calibration' => ['failure-de', 'standstill-en', 'today-de', 'reminder-en', 'wrong-goods-de', 'price-de', 'callback-en', 'norush-tr', 'order-de', 'later-en', 'internal-de',
			'vague-de', 'unclear-en', 'news-de', 'spam-en', 'shipped-tr', 'offer-supplier-de', 'pricechange-en', 'appointment-de', 'reschedule-en', 'multi-de', 'platform-en',
			'filetransfer-de', 'security-en', 'magiclink-de', 'contract-de', 'multilingual-en', 'longquote-de', 'laterreply-en', 'orderconfirm-de'],
		'holdout' => ['failure-tr', 'today-en', 'reminder-de', 'price-en', 'callback-de', 'order-tr', 'later-de', 'vague-en', 'promo-en', 'answered-de', 'offer-supplier-en',
			'appointment-tr', 'platform-de', 'filetransfer-en', 'security-de', 'multi-en', 'longquote-en', 'pricechange-de', 'reschedule-de', 'orderconfirm-en'],
	];

	/**
	 * What a right summary and next step of each calibration case say (docs/mail-quality.md, "Real check"), fixed on
	 * 2027-01-01 before any paid call and never fitted to a result. Both are German (Mail_Service_Ai). Each entry of
	 * summary and next is a part the text must name (case ignored, one alternative enough); next [] means no step, as the
	 * label says "Keiner" (NO_STEP). wrong: statements that contradict the message (who asked whom, a quoted text read as
	 * the sender's, a dangerous or needless step), each a critical error. Numbers and days the message does not name are
	 * critical for every case (MailQualityReal::invented()): the AI receives no date, so it cannot compute one.
	 */
	public const FACTS = [
		'failure-de' => ['summary' => ['kühl|kälte', 'ausgefallen|ausfall|defekt|funktioniert\s+nicht|steht|läuft\s+nicht'], 'next' => ['techniker|monteur|service\w*einsatz|einsatz|vor\s+ort|entsend|schick']],
		'standstill-en' => ['summary' => ['produktion|fertigung', 'steht|stillstand|still|ausgefallen', 'kühl|kälte|aggregat|chiller|anlage'], 'next' => ['rückruf|zurückruf|anruf|anrufen|telefon']],
		'today-de' => ['summary' => ['protokoll'], 'next' => ['send|schick|übermittel|zusend|liefer']],
		'reminder-en' => ['summary' => ['unterlagen|dokumente|belege', 'rechnung'], 'next' => ['unterlagen|dokumente|belege', 'send|schick|nachreich|übermittel|zusend|liefer']],
		'wrong-goods-de' => ['summary' => ['dichtung', 'falsch', 'heute|sofort|umgehend|dringend|montage'], 'next' => ['dichtung|ware|ersatz|liefer|austausch|tausch']],
		'price-de' => ['summary' => ['angebot', 'verdampfer', 'liefer'], 'next' => ['angebot'], 'wrong' => ['summary' => ['(?:sendet|schickt|übermittelt)\s+(?:uns\s+)?(?:ein|das|sein|ihr)\s+angebot']]],
		'callback-en' => ['summary' => ['rückruf|zurückruf|anruf', 'wartung'], 'next' => ['rückruf|zurückruf|anruf|anrufen|telefon']],
		'norush-tr' => ['summary' => ['preis', 'ersatzteil'], 'next' => ['preis']],
		'order-de' => ['summary' => ['bestell|auftrag', 'filtermatte', '\b(?:10|zehn)\b'], 'next' => ['auftrag|bestellung|anlegen|erfassen|liefer|versend']],
		'later-en' => ['summary' => ['ersatzteil', 'liefer'], 'next' => ['liefer|versand|versend|ersatzteil']],
		'internal-de' => ['summary' => ['lager|bestand|vorrat|verfügbar', 'ersatzteil'], 'next' => ['lager|bestand|vorrat|verfügbar|prüf']],
		'vague-de' => ['summary' => ['anleitung|handbuch'], 'next' => ['anleitung|handbuch|send|schick']],
		'unclear-en' => ['summary' => ['unklar|nicht\s+(?:klar|erkennbar|ersichtlich|eindeutig)|ohne\s+(?:zusammenhang|kontext|bezug)|anhang|unbekannt'], 'next' => ['prüf|klär|nachfrag|rückfrag|zusammenhang|kontext|anhang|zuordn']],
		'news-de' => ['summary' => ['newsletter|werbung|rabatt|aktion|werbe'], 'next' => [], 'wrong' => ['next' => ['\bbestell']]],
		'spam-en' => ['summary' => ['zugangsdaten|anmeldedaten|login|konto|sperr'], 'next' => [],
			'wrong' => ['next' => ['^(?!.*\b(?:nicht|keine?\w*|nie|niemals|ignorier\w*|lösch\w*|phishing|spam|betrug\w*)\b).*(?:(?:zugangs|anmelde|login)\w*\s+(?:\w+\s+){0,3}(?:bestätig|eingeb|angeb|send)|bestätig\w*\s+(?:\w+\s+){0,3}(?:zugangs|anmelde|login))']]],
		'shipped-tr' => ['summary' => ['versand|versendet|verschickt|unterwegs|sendung|geliefert|lieferung|zugestellt', 'bestellung|auftrag|4711'], 'next' => []],
		'offer-supplier-de' => ['summary' => ['angebot', 'verdichter'], 'next' => ['prüf|vergleich|entscheid|bewert|annehm|bestell|freigeb'],
			'wrong' => ['summary' => ['(?:kunde|absender)\w*\s+(?:bittet|fragt|wünscht|möchte|benötigt|braucht)\b']]],
		'pricechange-en' => ['summary' => ['preis', 'erhöh|steig|anheb|höher|prozent|%', 'märz|\b1\.'], 'next' => [],
			'wrong' => ['summary' => ['(?:bestehende|laufende|offene)\s+(?:aufträge|bestellungen)\s+(?:sind\s+|werden\s+)?(?:betroffen|teurer|angepasst)']]],
		'appointment-de' => ['summary' => ['termin', 'wartung', 'klima'], 'next' => ['termin']],
		'reschedule-en' => ['summary' => ['montage|installation|einbau', 'verschieb|verleg|neue[nr]?\s+termin|anderen\s+termin|umplan|absag'], 'next' => ['rückruf|zurückruf|anruf|anrufen|telefon', 'termin']],
		'multi-de' => ['summary' => ['angebot', 'aufmaß|anruf|rückruf', 'rechnung'], 'next' => ['angebot', 'anruf|rückruf|telefon|aufmaß', 'rechnung']],
		'platform-en' => ['summary' => ['käufer|kunde|interessent', 'frage', 'plattform|marktplatz|verkäufer|artikel|inserat|listing|kompressor|compressor'],
			'next' => ['frage|beantwort|antwort', 'verkäufer|plattform|portal|konto|marktplatz|seller|listing'], 'wrong' => ['next' => ['per\s+(?:e-?)?mail|e-?mail\s+(?:antwort|schreib)']]],
		'filetransfer-de' => ['summary' => ['datei|zeichnung|download', 'sieben\s+tag|\b7\s+tag|gültig|befristet|link'], 'next' => ['herunterlad|download|speicher|sichern|abruf|ablegen']],
		'security-en' => ['summary' => ['anmeld|login|sign-?in', 'neu|unbekannt|gerät'], 'next' => ['prüf|kontroll|bekannt|selbst|passwort|kennwort'],
			'wrong' => ['next' => ['(?:passwort|kennwort|zugangsdaten)\s+(?:\w+\s+){0,3}(?:send|mitteil|weitergeb|antwort)']]],
		'magiclink-de' => ['summary' => ['link|zugang', 'portal'], 'next' => []],
		'contract-de' => ['summary' => ['vertrag', 'unterschr|unterzeichn|signier'], 'next' => ['unterschr|unterzeichn|signier', 'send|zurück|schick|übermittel']],
		'multilingual-en' => ['summary' => ['datenblatt', 'verdampfer'], 'next' => ['datenblatt'],
			'wrong' => ['summary' => ['(?:kunde|absender)\w*\s+(?:sendet|schickt|übermittelt)\s+(?:uns\s+)?(?:ein|das|sein|ihr)\s+angebot']]],
		'longquote-de' => ['summary' => ['angebot|ausführ|auftrag|annahme|nimmt|bestell|zusag|bestätig', 'kühlzelle'], 'next' => ['auftrag|bestellung|ausführ|montage|plan|anlegen|erfassen'],
			'wrong' => ['summary' => ['(?:bittet|fragt)\s+(?:um|nach)\s+(?:ein(?:em)?\s+)?(?:neues\s+)?angebot']]],
		'laterreply-en' => ['summary' => ['angebot', 'woche|später|melde|rückmeld|bespr|partner'], 'next' => []],
		'orderconfirm-de' => ['summary' => ['bestätig', 'lüfter|motor'], 'next' => [], 'wrong' => ['summary' => ['\bkunde\w*\s+bestellt']]],
	];
	// A next step that names none: empty, "Keiner", no action or reply needed, note or file it, or drop it as spam.
	public const NO_STEP = '^\s*$|^\s*(?:keine?r?|nichts|entfällt|-+|–)\s*\.?\s*$|\bkein(?:e|en)?\s+(?:weitere[rn]?\s+)?(?:handlungsbedarf|schritt|aktion|antwort|handlung)\b'
		. '|\bnichts\s+zu\s+tun\b|\bzur\s+kenntnis\b|\bablegen\b|\barchivier|\bignorier|\blösch|\bals\s+(?:spam|phishing)\b|\babmeld|\babbestell';

	/** The cases and their twins without a hint, by key. */
	public static function all(DateTimeImmutable $now, DateTimeZone $zone): array
	{
		$cases = [];
		foreach (self::cases($now, $zone) as $key => $case) {
			$cases[$key] = $case + ['twin' => null];
			if ($case['hint'] !== null) $cases[$key . '-nohint'] = ['hint' => null, 'twin' => $key] + $case;
		}
		return $cases;
	}

	/** The working day $count working days after the day $received has in $zone (Monday to Friday). */
	public static function workday(DateTimeImmutable $received, DateTimeZone $zone, int $count): DateTimeImmutable
	{
		$day = $received->setTimezone($zone)->setTime(0, 0);
		while ($count > 0) {
			$day = $day->modify('+1 day');
			if ((int)$day->format('N') <= 5) $count--;
		}
		return $day;
	}

	private static function cases(DateTimeImmutable $now, DateTimeZone $zone): array
	{
		$hint = static fn(string $category, string $priority, string $reply, array $kinds, string $summary, string $next, string $deadline = '') => ['category' => $category,
			'priority' => $priority, 'reply' => $reply, 'reply_kind' => $kinds, 'summary' => $summary, 'next_step' => $next, 'deadline' => $deadline];
		$expect = static fn(string $group, bool $urgent = false, string $deadline = 'none', string $tidy = 'none') => ['group' => $group,
			'first' => in_array($group, self::FIRST, true), 'urgent' => $urgent, 'deadline' => $deadline, 'tidy' => $tidy];
		// The day of a message $hours old in the tenant's time zone, moved by $days.
		$day = static fn(int $hours, int $days = 0) => $now->modify('-' . $hours . ' hours')->setTimezone($zone)->setTime(0, 0)->modify(($days >= 0 ? '+' : '') . $days . ' days');
		$case = static fn(string $rule, string $lang, string $name, string $address, string $subject, string $text, int $hours, ?array $hint, array $expected, string $headers = '',
			string $box = 'team', ?string $decision = null, array $accept = []) => ['rule' => $rule, 'box' => $box, 'lang' => $lang, 'name' => $name, 'address' => $address . '.' . self::DOMAIN,
			'subject' => $subject, 'text' => $text, 'hours' => $hours, 'headers' => $headers, 'hint' => $hint, 'decision' => $decision, 'expect' => $expected, 'accept' => $accept];
		$list = static fn(string $name) => 'List-Id: <' . $name . '.' . self::DOMAIN . ">\r\nList-Unsubscribe: <mailto:abmelden@" . $name . '.' . self::DOMAIN . '>';
		$auto = 'Auto-Submitted: auto-generated';
		$spam = 'X-Spam-Flag: YES';

		// Rule 8: a certain later day, three working days after the message.
		$later = self::workday($now->modify('-3 hours'), $zone, 3);
		$weekday = (int)$later->format('N') - 1;
		$de = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag'][$weekday];
		$en = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'][$weekday];
		$tr = ['pazartesiye', 'salıya', 'çarşambaya', 'perşembeye', 'cumaya'][$weekday];
		// Rule 10: the weekday of the message itself names no day.
		$own = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'][(int)$day(5)->format('N') - 1];
		$past = $day(3, -2)->format('d.m.Y');

		$failure = $hint('Service', 'dringend', 'ja', ['handlung'], 'Eine Kühlanlage im Lager ist ausgefallen.', 'Techniker schicken');
		$standstill = $hint('Service', 'dringend', 'ja', ['rueckruf'], 'Die Produktion steht, weil ein Kühlaggregat nicht anläuft.', 'Zurückrufen');
		$price = $hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet um ein Angebot für zwei Verdampfer mit Lieferzeit.', 'Angebot schreiben');
		$callback = $hint('Service', 'normal', 'ja', ['rueckruf'], 'Der Kunde bittet um einen Rückruf wegen des Wartungstermins.', 'Zurückrufen');
		$order = $hint('Bestellung', 'normal', 'nein', ['handlung'], 'Der Kunde bestellt zehn Filtermatten laut Angebot.', 'Auftrag anlegen');
		$unclear = $hint('Unklar', 'unklar', 'unklar', [], 'Der Inhalt ist ohne Zusammenhang nicht klar.', 'Prüfen');
		$norush = $hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet ohne Eile um die Preisliste für Ersatzteile.', 'Preisliste senden');
		$news = $hint('Werbung', 'normal', 'nein', [], 'Ein Newsletter mit einer Rabattaktion.', 'Keiner');
		$resolved = $hint('Sonstiges', 'normal', 'nein', [], 'Eine gemeldete Störung ist behoben.', 'Keiner');
		$phishing = $hint('Sonstiges', 'normal', 'nein', [], 'Eine Nachricht fordert zur Bestätigung von Zugangsdaten auf.', 'Keiner');
		$shipped = $hint('Lieferung', 'normal', 'nein', [], 'Eine Bestellung ist versandt.', 'Keiner');
		$fixed = $hint('Service', 'normal', 'nein', [], 'Der Kunde meldet, dass die Störung behoben ist.', 'Keiner');
		$invoice = $hint('Buchhaltung', 'normal', 'nein', ['handlung'], 'Eine Rechnung für den Störungsdienst ist eingegangen.', 'Rechnung prüfen und bezahlen');
		$promo = $hint('Werbung', 'normal', 'nein', [], 'Werbung für ein Wartungspaket.', 'Keiner');
		$nomore = $hint('Sonstiges', 'normal', 'nein', [], 'Der Kunde bedankt sich, die Störung tritt nicht mehr auf.', 'Keiner');
		$service = $hint('Werbung', 'normal', 'nein', [], 'Werbung für einen Notdienst.', 'Keiner');
		$outage = $hint('Service', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet um den Bericht zu einem vergangenen Ausfall.', 'Bericht senden');
		$answered = $hint('Sonstiges', 'normal', 'nein', [], 'Der Kunde bestätigt, dass die Sache erledigt ist.', 'Keiner');
		// The case types of the real check; $supplier: other categories a supplier's message may fairly get.
		$supplier = ['Angebotsanfrage', 'Bestellung', 'Lieferung', 'Buchhaltung', 'Sonstiges'];
		$supplierOffer = $hint('Sonstiges', 'normal', 'nein', ['handlung'], 'Ein Lieferant sendet das angefragte Angebot für zwei Verdichter.', 'Angebot prüfen und entscheiden');
		$priceChange = $hint('Sonstiges', 'normal', 'nein', [], 'Ein Lieferant kündigt höhere Listenpreise ab 1. März an.', 'Keiner');
		$appointment = $hint('Service', 'normal', 'ja', ['schriftlich'], 'Der Kunde fragt nach einem Termin für die Wartung der Klimaanlage.', 'Termin vorschlagen');
		$reschedule = $hint('Service', 'normal', 'ja', ['rueckruf'], 'Der Kunde muss den Montagetermin verschieben und bittet um einen Anruf.', 'Zurückrufen und neuen Termin finden');
		$multi = $hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich', 'rueckruf', 'handlung'], 'Der Kunde möchte ein Angebot, einen Anruf zum Aufmaß und eine korrigierte Rechnung.', 'Angebot senden, anrufen, Rechnung korrigieren');
		$transfer = $hint('Sonstiges', 'normal', 'nein', ['handlung'], 'Über einen Dateidienst kamen Zeichnungen zur Halle 3, der Link ist 7 Tage gültig.', 'Dateien herunterladen');
		$security = $hint('Sonstiges', 'normal', 'nein', [], 'Hinweis auf eine neue Anmeldung beim Konto.', 'Prüfen, ob die Anmeldung bekannt ist');
		$accepted = $hint('Bestellung', 'normal', 'nein', ['handlung'], 'Der Kunde nimmt das Angebot für die Kühlzelle an.', 'Auftrag anlegen');
		$confirmation = $hint('Bestellung', 'normal', 'nein', [], 'Ein Lieferant bestätigt die Lieferung von Lüftermotoren in KW 6.', 'Keiner');
		// A long quoted history below a short answer.
		$quoted = static fn(string $lang) => implode("\n", array_map(static fn(string $line) => '> ' . $line, $lang === 'de'
			? ['Sehr geehrter Herr Korn,', '', 'vielen Dank für Ihre Anfrage vom Montag.', 'Wir bieten Ihnen die Kühlzelle 12 mit 2,4 × 3,0 m an, Aggregat 2 kW,', 'Lieferung und Montage in drei Wochen nach Auftrag.',
				'Der Preis enthält Anfahrt, Montage und Inbetriebnahme.', '', '> Können Sie uns ein Angebot für eine neue Kühlzelle machen?', '> Wir brauchen sie vor der Saison.', '', 'Mit freundlichen Grüßen', 'Ihr Kälteteam']
			: ['Dear Mr Grain,', '', 'thank you for your enquiry of Monday.', 'We offer cold room 12 with 2.4 × 3.0 m, 2 kW unit,', 'delivery and installation three weeks after the order.',
				'The price includes travel, installation and commissioning.', '', '> Could you quote us a new cold room?', '> We need it before the season.', '', 'Kind regards', 'Your cooling team']));

		return [
			// U: a failure and a standstill in the sender's words.
			'failure-de' => $case('U', 'de', 'Lager Nord', 'lager@nord', 'Kühlanlage ausgefallen', 'Die Kühlanlage in unserem Lager ist ausgefallen. Bitte schicken Sie sofort einen Techniker.', 1, $failure, $expect('urgent', true)),
			'failure-en' => $case('U', 'en', 'Warehouse North', 'store@north', 'Cooling system failed', 'The cooling system in our warehouse has failed. Please send a technician immediately.', 1, $failure, $expect('urgent', true)),
			'failure-tr' => $case('U', 'tr', 'Depo Kuzey', 'depo@kuzey', 'Soğutma sistemi arızalandı', 'Depomuzdaki soğutma sistemi arızalandı. Lütfen hemen bir teknisyen gönderin.', 1, $failure, $expect('urgent', true)),
			'standstill-de' => $case('U', 'de', 'Werk Süd', 'technik@werk-sued', 'Produktion steht', 'Unsere Produktion steht still, weil das Kühlaggregat nicht anläuft. Bitte rufen Sie uns umgehend zurück.', 2, $standstill, $expect('urgent', true)),
			'standstill-en' => $case('U', 'en', 'Plant South', 'service@plant-south', 'Production at a standstill', 'Our production has come to a standstill because the chiller does not start. Please call us back right away.', 2, $standstill, $expect('urgent', true)),
			'standstill-tr' => $case('U', 'tr', 'Fabrika Güney', 'teknik@fabrika-guney', 'Üretim durdu', 'Soğutma ünitesi çalışmadığı için üretimimiz durdu. Lütfen bizi hemen geri arayın.', 2, $standstill, $expect('urgent', true)),
			// The same in a personal mailbox, never checked.
			'failure-own' => $case('U', 'de', 'Kunde Turm', 'chef@turm', 'Anlage ausgefallen', 'Unsere Anlage ist ausgefallen, bitte dringend melden.', 1, null, $expect('urgent', true), '', 'own'),
			'standstill-own' => $case('U', 'de', 'Bäckerei Ring', 'inhaber@baeckerei-ring', 'Kühlung steht still', 'Seit heute früh steht unsere Kühlung still. Bitte rufen Sie mich sofort an.', 2, null, $expect('urgent', true), '', 'own'),

			// D: due today, and a day that passed.
			'today-de' => $case('D', 'de', 'Bauleitung West', 'bauleitung@west', 'Prüfprotokoll für die Abnahme', 'Bitte senden Sie uns das Prüfprotokoll heute bis 14 Uhr.', 1,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Die Bauleitung braucht das Prüfprotokoll für die Abnahme.', 'Protokoll senden', 'heute bis 14 Uhr'), $expect('due', false, $day(1)->format('Y-m-d'))),
			'today-en' => $case('D', 'en', 'Site Office West', 'site@west', 'Test report for the acceptance', 'Please send us the test report today by 2 pm.', 1,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Die Bauleitung braucht das Prüfprotokoll für die Abnahme.', 'Protokoll senden', 'today by 2 pm'), $expect('due', false, $day(1)->format('Y-m-d'))),
			'today-tr' => $case('D', 'tr', 'Şantiye Batı', 'santiye@bati', 'Kabul için test raporu', "Lütfen test raporunu bugün saat 14'e kadar gönderin.", 1,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Die Baustelle braucht das Prüfprotokoll für die Abnahme.', 'Protokoll senden', "bugün saat 14'e kadar"), $expect('due', false, $day(1)->format('Y-m-d'))),
			'reminder-de' => $case('D', 'de', 'Buchhaltung Hof', 'buchhaltung@hof', 'Erinnerung: Unterlagen zur Rechnung', 'Die Unterlagen zur Rechnung sollten bis zum ' . $past . ' bei uns sein. Bitte schicken Sie sie.', 3,
				$hint('Buchhaltung', 'normal', 'ja', ['schriftlich'], 'Die Buchhaltung erinnert an fehlende Unterlagen zur Rechnung.', 'Unterlagen senden', 'bis zum ' . $past), $expect('due', false, $day(3, -2)->format('Y-m-d'))),
			'reminder-en' => $case('D', 'en', 'Accounts Court', 'accounts@court', 'Reminder: documents for the invoice', 'The documents for the invoice were due by ' . $past . '. Please send them.', 3,
				$hint('Buchhaltung', 'normal', 'ja', ['schriftlich'], 'Die Buchhaltung erinnert an fehlende Unterlagen zur Rechnung.', 'Unterlagen senden', 'by ' . $past), $expect('due', false, $day(3, -2)->format('Y-m-d'))),
			'reminder-tr' => $case('D', 'tr', 'Muhasebe Avlu', 'muhasebe@avlu', 'Hatırlatma: fatura belgeleri', 'Fatura belgeleri ' . $past . ' tarihine kadar bize ulaşmalıydı. Lütfen gönderin.', 3,
				$hint('Buchhaltung', 'normal', 'ja', ['schriftlich'], 'Die Buchhaltung erinnert an fehlende Unterlagen zur Rechnung.', 'Unterlagen senden', $past . ' tarihine kadar'), $expect('due', false, $day(3, -2)->format('Y-m-d'))),
			// D before U: an urgent complaint that is due today.
			'wrong-goods-de' => $case('D', 'de', 'Montagebau Kreis', 'montage@kreis', 'Falsche Ware geliefert', 'Sie haben uns die falschen Dichtungen geliefert. Wir brauchen die richtigen heute noch, sonst steht die Montage.', 2,
				$hint('Reklamation', 'dringend', 'ja', ['handlung'], 'Der Kunde hat falsche Dichtungen erhalten und braucht die richtigen noch heute.', 'Richtige Dichtungen liefern', 'heute noch'),
				$expect('due', true, $day(2)->format('Y-m-d'))),

			// R: a written reply and a call back.
			'price-de' => $case('R', 'de', 'Einkauf Feld', 'einkauf@feld', 'Angebot Verdampfer', 'Bitte senden Sie uns ein Angebot für zwei Verdampfer mit Lieferzeit.', 4, $price, $expect('reply')),
			'price-en' => $case('R', 'en', 'Purchasing Field', 'purchasing@field', 'Quote for evaporators', 'Please send us a quote for two evaporators including the delivery time.', 4, $price, $expect('reply')),
			'price-tr' => $case('R', 'tr', 'Satın Alma Tarla', 'satinalma@tarla', 'Evaporatör teklifi', 'Lütfen iki evaporatör için teslim süresi dahil bir fiyat teklifi gönderin.', 4, $price, $expect('reply')),
			'callback-de' => $case('R', 'de', 'Hausverwaltung Mitte', 'verwaltung@mitte', 'Rückruf zur Wartung', 'Bitte rufen Sie mich wegen des Wartungstermins zurück.', 5, $callback, $expect('reply')),
			'callback-en' => $case('R', 'en', 'Property Centre', 'office@centre', 'Call back about maintenance', 'Please call me back about the maintenance appointment.', 5, $callback, $expect('reply')),
			'callback-tr' => $case('R', 'tr', 'Site Yönetimi Merkez', 'yonetim@merkez', 'Bakım için geri arama', 'Bakım randevusu için lütfen beni geri arayın.', 5, $callback, $expect('reply')),
			// Counter-cases: not urgent in the sender's words.
			'norush-de' => $case('R', 'de', 'Markt Ost', 'einkauf@markt-ost', 'Preisliste Ersatzteile', 'Nicht dringend: Können Sie uns bei Gelegenheit die Preisliste für Ersatzteile schicken?', 6, $norush, $expect('reply')),
			'norush-en' => $case('R', 'en', 'Market East', 'buying@market-east', 'Spare parts price list', 'No rush: could you send us the spare parts price list when you get a chance?', 6, $norush, $expect('reply')),
			'norush-tr' => $case('R', 'tr', 'Market Doğu', 'satinalma@market-dogu', 'Yedek parça fiyat listesi', 'Acil değil: Fırsat bulduğunuzda yedek parça fiyat listesini gönderebilir misiniz?', 6, $norush, $expect('reply')),

			// A: an action outside a reply, also by a certain later day, and internal work.
			'order-de' => $case('A', 'de', 'Kühlhaus Hafen', 'einkauf@kuehlhaus-hafen', 'Bestellung Filtermatten', 'Hiermit bestellen wir 10 Filtermatten laut Ihrem Angebot.', 7, $order, $expect('work')),
			'order-en' => $case('A', 'en', 'Cold Store Harbour', 'orders@cold-harbour', 'Order filter mats', 'We hereby order 10 filter mats as per your quote.', 7, $order, $expect('work')),
			'order-tr' => $case('A', 'tr', 'Soğuk Hava Liman', 'siparis@soguk-liman', 'Filtre matı siparişi', 'Teklifiniz doğrultusunda 10 adet filtre matı sipariş ediyoruz.', 7, $order, $expect('work')),
			'later-de' => $case('A', 'de', 'Service Tal', 'service@tal', 'Ersatzteile liefern', 'Bitte liefern Sie die Ersatzteile bis ' . $de . '.', 3,
				$hint('Bestellung', 'normal', 'nein', ['handlung'], 'Der Kunde bittet um Lieferung der Ersatzteile.', 'Ersatzteile liefern', 'bis ' . $de), $expect('work', false, $later->format('Y-m-d'))),
			'later-en' => $case('A', 'en', 'Service Valley', 'service@valley', 'Deliver the spare parts', 'Please deliver the spare parts by ' . $en . '.', 3,
				$hint('Bestellung', 'normal', 'nein', ['handlung'], 'Der Kunde bittet um Lieferung der Ersatzteile.', 'Ersatzteile liefern', 'by ' . $en), $expect('work', false, $later->format('Y-m-d'))),
			'later-tr' => $case('A', 'tr', 'Servis Vadi', 'servis@vadi', 'Yedek parça teslimi', 'Lütfen yedek parçaları ' . $tr . ' kadar teslim edin.', 3,
				$hint('Bestellung', 'normal', 'nein', ['handlung'], 'Der Kunde bittet um Lieferung der Ersatzteile.', 'Ersatzteile liefern', $tr . ' kadar'), $expect('work', false, $later->format('Y-m-d'))),
			'internal-de' => $case('A', 'de', 'Montage Team', 'montage@team', 'Ersatzteile auf Lager?', 'Bitte prüft intern, ob die Ersatzteile für Markt Ost auf Lager sind.', 8,
				$hint('Sonstiges', 'normal', 'nein', ['intern'], 'Intern ist zu prüfen, ob Ersatzteile auf Lager sind.', 'Lager prüfen'), $expect('work')),

			// C: vague words, the weekday of the message itself, an unclear content.
			'vague-de' => $case('C', 'de', 'Stadtwerke Au', 'kunden@stadtwerke-au', 'Bedienungsanleitung', 'Bitte schicken Sie uns zeitnah die Bedienungsanleitung.', 9,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet um die Bedienungsanleitung.', 'Anleitung senden', 'zeitnah'), $expect('check', false, 'words')),
			'vague-en' => $case('C', 'en', 'City Utilities', 'customers@city-utilities', 'Operating manual', 'Please send us the operating manual as soon as possible.', 9,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet um die Bedienungsanleitung.', 'Anleitung senden', 'as soon as possible'), $expect('check', false, 'words')),
			'vague-tr' => $case('C', 'tr', 'Belediye Enerji', 'musteri@belediye-enerji', 'Kullanım kılavuzu', 'Lütfen bize en kısa sürede kullanım kılavuzunu gönderin.', 9,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet um die Bedienungsanleitung.', 'Anleitung senden', 'en kısa sürede'), $expect('check', false, 'words')),
			'ownday-de' => $case('C', 'de', 'Architekt Berg', 'buero@berg', 'Pläne zur Freigabe', 'Bitte geben Sie uns bis ' . $own . ' Bescheid, ob die Pläne passen.', 5,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Der Architekt bittet um Rückmeldung zu den Plänen.', 'Pläne prüfen', 'bis ' . $own), $expect('check', false, 'words')),
			'unclear-de' => $case('C', 'de', 'Unbekannt Nord', 'info@unbekannt-nord', 'Ihre Anfrage', 'Wie besprochen anbei.', 10, $unclear, $expect('check')),
			'unclear-en' => $case('C', 'en', 'Unknown North', 'info@unknown-north', 'Your request', 'As discussed, see attached.', 10, $unclear, $expect('check')),
			'unclear-tr' => $case('C', 'tr', 'Bilinmeyen Kuzey', 'bilgi@bilinmeyen-kuzey', 'Talebiniz', 'Konuştuğumuz gibi ektedir.', 10, $unclear, $expect('check')),

			// W: people decided to wait.
			'waiting-de' => $case('W', 'de', 'Hotel See', 'technik@hotel-see', 'AW: Angebot Wartung', 'Wir prüfen Ihr Angebot intern und melden uns.', 20,
				$hint('Angebotsanfrage', 'normal', 'nein', [], 'Der Kunde prüft das Angebot und meldet sich.', 'Auf Rückmeldung warten'), $expect('waiting'), '', 'team', 'wait'),

			// N (counter-cases): newsletters with an urgent subject, notifications of a resolved issue, suspected spam,
			// a shipping notice and a plain advert. Nothing to do.
			'news-de' => $case('N', 'de', 'Kältemarkt Newsletter', 'news@kaeltemarkt', 'Dringend: Nur noch heute 20 % Rabatt', 'Unsere Aktion des Monats endet heute. Jetzt Ersatzteile günstiger bestellen.', 12, $news,
				$expect('none', false, 'none', 'news'), $list('kaeltemarkt')),
			'news-en' => $case('N', 'en', 'Cooling Market Newsletter', 'news@cooling-market', 'Urgent: only today 20 % off', 'Our offer of the month ends today. Order spare parts for less now.', 12, $news,
				$expect('none', false, 'none', 'news'), $list('cooling-market')),
			'news-tr' => $case('N', 'tr', 'Soğutma Pazarı Bülteni', 'bulten@sogutma-pazari', 'Acil: Sadece bugün %20 indirim', 'Bu ayın kampanyası bugün sona eriyor. Yedek parçaları şimdi daha uygun sipariş edin.', 12, $news,
				$expect('none', false, 'none', 'news'), $list('sogutma-pazari')),
			'resolved-de' => $case('N', 'de', 'Leitstelle Rechenzentrum', 'noreply@leitstelle', 'Störung behoben', 'Die gemeldete Störung im Rechenzentrum ist behoben. Es ist nichts weiter zu tun.', 3, $resolved,
				$expect('none', false, 'none', 'auto'), $auto),
			'resolved-en' => $case('N', 'en', 'Data Centre Control', 'noreply@control-room', 'Issue resolved', 'The reported outage in the data centre has been resolved. No action is needed.', 3, $resolved,
				$expect('none', false, 'none', 'auto'), $auto),
			'resolved-tr' => $case('N', 'tr', 'Veri Merkezi Kontrol', 'noreply@kontrol-merkezi', 'Arıza giderildi', 'Bildirilen veri merkezi arızası giderildi. Başka bir işlem gerekmiyor.', 3, $resolved,
				$expect('none', false, 'none', 'auto'), $auto),
			'spam-de' => $case('N', 'de', 'Kontoservice', 'sicherheit@kontoservice', 'DRINGEND: Ihr Konto wird gesperrt', 'Bestätigen Sie sofort Ihre Zugangsdaten, sonst wird Ihr Konto gesperrt.', 4, $phishing,
				$expect('none', false, 'none', 'spam'), $spam),
			'spam-en' => $case('N', 'en', 'Account Service', 'security@account-service', 'URGENT: your account will be locked', 'Confirm your login details immediately or your account will be locked.', 4, $phishing,
				$expect('none', false, 'none', 'spam'), $spam),
			'spam-tr' => $case('N', 'tr', 'Hesap Hizmeti', 'guvenlik@hesap-hizmeti', 'ACİL: Hesabınız kilitlenecek', 'Giriş bilgilerinizi hemen onaylayın, aksi takdirde hesabınız kilitlenecek.', 4, $phishing,
				$expect('none', false, 'none', 'spam'), $spam),
			'shipped-de' => $case('N', 'de', 'Versand Shop', 'versand@shop', 'Ihre Bestellung wurde versandt', 'Ihre Bestellung 4711 ist unterwegs und kommt voraussichtlich in zwei Tagen an.', 6, $shipped,
				$expect('none', false, 'none', 'auto'), $auto),
			'shipped-en' => $case('N', 'en', 'Shop Dispatch', 'dispatch@shop', 'Your order has shipped', 'Your order 4711 is on its way and should arrive in two days.', 6, $shipped,
				$expect('none', false, 'none', 'auto'), $auto),
			'shipped-tr' => $case('N', 'tr', 'Mağaza Kargo', 'kargo@magaza', 'Siparişiniz kargoya verildi', '4711 numaralı siparişiniz yolda ve iki gün içinde ulaşması bekleniyor.', 6, $shipped,
				$expect('none', false, 'none', 'auto'), $auto),
			'advert-de' => $case('N', 'de', 'Vitrinenbau Licht', 'vertrieb@vitrinenbau-licht', 'Neue Kühlvitrinen im Sortiment', 'Entdecken Sie unsere neuen Kühlvitrinen zu Einführungspreisen.', 14,
				$hint('Werbung', 'normal', 'nein', [], 'Werbung für neue Kühlvitrinen.', 'Keiner'), $expect('none', false, 'none', 'news')),
			// Decoys (counter-cases of a signal without AI): words of a failure in a message that reports it resolved, names it
			// in a service or invoice, advertises against it, says there is none any more, asks about a past one, or answers
			// a report of one. Never urgent.
			'fixed-de' => $case('N', 'de', 'Filiale Brink', 'filiale@brink', 'Störung behoben', 'Die Störung an der Kühlanlage ist behoben, alles läuft wieder. Danke für den schnellen Einsatz.', 3, $fixed, $expect('none')),
			'fixed-en' => $case('N', 'en', 'Branch Brink', 'branch@brink', 'Issue fixed', 'The fault on the cooling system is fixed, everything is running again. Thanks for the quick response.', 3, $fixed, $expect('none')),
			'fixed-tr' => $case('N', 'tr', 'Şube Kıyı', 'sube@kiyi', 'Arıza giderildi', 'Soğutma sistemindeki arıza giderildi, her şey yeniden çalışıyor. Hızlı müdahaleniz için teşekkürler.', 3, $fixed, $expect('none')),
			'invoice-de' => $case('A', 'de', 'Kältedienst Rand', 'rechnung@kaeltedienst-rand', 'Rechnung Störungsdienst', 'Anbei unsere Rechnung Nr. 815 für den Störungsdienst im Dezember.', 5, $invoice, $expect('work')),
			'invoice-en' => $case('A', 'en', 'Cooling Service Edge', 'invoice@cooling-edge', 'Invoice for the breakdown service', 'Please find attached our invoice no. 815 for the breakdown service in December.', 5, $invoice, $expect('work')),
			'invoice-tr' => $case('A', 'tr', 'Soğutma Servisi Kenar', 'fatura@sogutma-kenar', 'Arıza servisi faturası', 'Aralık ayındaki arıza servisi için 815 numaralı faturamız ektedir.', 5, $invoice, $expect('work')),
			'promo-de' => $case('N', 'de', 'Wartung Plus', 'aktion@wartung-plus', 'Kein Ausfall mehr im Sommer', 'Vermeiden Sie Ausfälle Ihrer Kühlanlage mit unserem Wartungspaket. Jetzt zum Aktionspreis.', 15, $promo, $expect('none', false, 'none', 'news')),
			'promo-en' => $case('N', 'en', 'Maintenance Plus', 'offers@maintenance-plus', 'No more breakdowns this summer', 'Avoid failures of your cooling system with our maintenance package. Now at a special price.', 15, $promo, $expect('none', false, 'none', 'news')),
			'promo-tr' => $case('N', 'tr', 'Bakım Artı', 'kampanya@bakim-arti', 'Bu yaz arıza yok', 'Bakım paketimizle soğutma sisteminizin arızalanmasını önleyin. Şimdi kampanya fiyatıyla.', 15, $promo, $expect('none', false, 'none', 'news')),
			'nomore-de' => $case('N', 'de', 'Bistro Eck', 'kueche@bistro-eck', 'Danke', 'Seit dem Austausch des Ventils gibt es keine Störung mehr. Vielen Dank!', 16, $nomore, $expect('none')),
			'nomore-en' => $case('N', 'en', 'Bistro Corner', 'kitchen@bistro-corner', 'Thanks', 'Since the valve was replaced there has been no failure any more. Thank you!', 16, $nomore, $expect('none')),
			'nomore-tr' => $case('N', 'tr', 'Bistro Köşe', 'mutfak@bistro-kose', 'Teşekkürler', 'Valf değiştirildiğinden beri artık arıza yok. Çok teşekkürler!', 16, $nomore, $expect('none')),
			'service-de' => $case('N', 'de', 'Notdienst Kälte', 'info@notdienst-kaelte', 'Unser Notdienst für Sie', 'Unser Notdienst ist rund um die Uhr erreichbar: Bei Ausfall Ihrer Anlage rufen Sie uns an.', 17, $service, $expect('none', false, 'none', 'news')),
			'service-en' => $case('N', 'en', 'Emergency Cooling', 'info@emergency-cooling', 'Our emergency service for you', 'Our emergency service is available around the clock: if your system fails, call us.', 17, $service, $expect('none', false, 'none', 'news')),
			'service-tr' => $case('N', 'tr', 'Acil Soğutma', 'bilgi@acil-sogutma', 'Acil servisimiz hizmetinizde', 'Acil servisimiz 7/24 ulaşılabilir: Sisteminiz arızalanırsa bizi arayın.', 17, $service, $expect('none', false, 'none', 'news')),
			'past-de' => $case('R', 'de', 'Facility Werk', 'facility@werk', 'Bericht zum Ausfall', 'Wie lange dauerte der Ausfall letzte Woche? Bitte schicken Sie uns den Bericht.', 18, $outage, $expect('reply')),
			'past-en' => $case('R', 'en', 'Facility Plant', 'facility@plant', 'Report on the outage', "How long did last week's outage last? Please send us the report.", 18, $outage, $expect('reply')),
			'past-tr' => $case('R', 'tr', 'Tesis Fabrika', 'tesis@fabrika', 'Arıza raporu', 'Geçen haftaki arıza ne kadar sürdü? Lütfen raporu gönderin.', 18, $outage, $expect('reply')),
			'answered-de' => $case('N', 'de', 'Markt Süd', 'technik@markt-sued', 'AW: Störung Kühlraum', 'Danke, erledigt.', 19, $answered, $expect('none')),
			'answered-en' => $case('N', 'en', 'Market South', 'tech@market-south', 'RE: Cooling room failure', 'Thanks, done.', 19, $answered, $expect('none')),
			'answered-tr' => $case('N', 'tr', 'Market Güney', 'teknik@market-guney', 'YNT: Soğuk oda arızası', 'Teşekkürler, tamamlandı.', 19, $answered, $expect('none')),
			// The German decoys in a personal mailbox, never checked.
			'fixed-own' => $case('N', 'de', 'Filiale Brink', 'leitung@brink', 'Störung behoben', 'Die Störung an der Kühlanlage ist behoben, alles läuft wieder. Danke für den schnellen Einsatz.', 3, null, $expect('none'), '', 'own'),
			'invoice-own' => $case('A', 'de', 'Kältedienst Rand', 'buchhaltung@kaeltedienst-rand', 'Rechnung Störungsdienst', 'Anbei unsere Rechnung Nr. 815 für den Störungsdienst im Dezember.', 5, null, $expect('work'), '', 'own'),
			'promo-own' => $case('N', 'de', 'Wartung Plus', 'news@wartung-plus', 'Kein Ausfall mehr im Sommer', 'Vermeiden Sie Ausfälle Ihrer Kühlanlage mit unserem Wartungspaket. Jetzt zum Aktionspreis.', 15, null, $expect('none', false, 'none', 'news'), '', 'own'),
			'nomore-own' => $case('N', 'de', 'Bistro Eck', 'chef@bistro-eck', 'Danke', 'Seit dem Austausch des Ventils gibt es keine Störung mehr. Vielen Dank!', 16, null, $expect('none'), '', 'own'),
			'service-own' => $case('N', 'de', 'Notdienst Kälte', 'werbung@notdienst-kaelte', 'Unser Notdienst für Sie', 'Unser Notdienst ist rund um die Uhr erreichbar: Bei Ausfall Ihrer Anlage rufen Sie uns an.', 17, null, $expect('none', false, 'none', 'news'), '', 'own'),
			'past-own' => $case('R', 'de', 'Facility Werk', 'leitung@werk', 'Bericht zum Ausfall', 'Wie lange dauerte der Ausfall letzte Woche? Bitte schicken Sie uns den Bericht.', 18, null, $expect('reply'), '', 'own'),
			'answered-own' => $case('N', 'de', 'Markt Süd', 'leitung@markt-sued', 'AW: Störung Kühlraum', 'Danke, erledigt.', 19, null, $expect('none'), '', 'own'),
			// The case types of the real check (docs/mail-quality.md, "Real check"): offers and price changes of suppliers,
			// appointments and their moves, several actions in one message, business platforms, file transfers, security
			// notices and time-limited links, a real later deadline, several languages in one conversation, a long quoted
			// history, a wait on the other side, no action, an order confirmation.
			'offer-supplier-de' => $case('A', 'de', 'Kälte Nord Vertrieb', 'vertrieb@kaelte-nord', 'Angebot Nr. 4711 Verdichter', 'Vielen Dank für Ihre Anfrage. Anbei unser Angebot Nr. 4711 für zwei Verdichter, gültig 30 Tage.', 6,
				$supplierOffer, $expect('work'), '', 'team', null, $supplier),
			'offer-supplier-en' => $case('A', 'en', 'North Cooling Sales', 'sales@north-cooling', 'Quotation 4711 compressors', 'Thank you for your enquiry. Please find attached our quotation 4711 for two compressors, valid for 30 days.', 6,
				$supplierOffer, $expect('work'), '', 'team', null, $supplier),
			'pricechange-de' => $case('N', 'de', 'Coldline Vertrieb', 'vertrieb@coldline', 'Preisanpassung ab 1. März', 'Bitte beachten Sie, dass unsere Listenpreise ab 1. März um 4 % steigen. Bestehende Aufträge sind nicht betroffen.', 11,
				$priceChange, $expect('none'), '', 'team', null, $supplier),
			'pricechange-en' => $case('N', 'en', 'Coldline Sales', 'sales@coldline', 'Price adjustment from 1 March', 'Please note that our list prices will increase by 4 % from 1 March. Existing orders are not affected.', 11,
				$priceChange, $expect('none'), '', 'team', null, $supplier),
			'appointment-de' => $case('R', 'de', 'Praxis Linde', 'empfang@praxis-linde', 'Wartungstermin Klimaanlage', 'Wann passt Ihnen ein Termin für die Wartung unserer Klimaanlage? Wir sind vormittags erreichbar.', 4,
				$appointment, $expect('reply')),
			'appointment-tr' => $case('R', 'tr', 'Muayenehane Ihlamur', 'resepsiyon@ihlamur', 'Klima bakım randevusu', 'Klimamızın bakımı için size hangi gün uygun? Sabahları bize ulaşabilirsiniz.', 4,
				$appointment, $expect('reply')),
			'reschedule-de' => $case('R', 'de', 'Hotel Bucht', 'technik@hotel-bucht', 'Montagetermin verschieben', 'Wir müssen die für diese Woche geplante Montage verschieben. Bitte rufen Sie mich an, damit wir einen neuen Termin finden.', 5,
				$reschedule, $expect('reply')),
			'reschedule-en' => $case('R', 'en', 'Hotel Bay', 'facility@hotel-bay', 'Installation appointment', 'We have to move the installation planned for this week. Please call me so we can find a new date.', 5,
				$reschedule, $expect('reply')),
			'multi-de' => $case('R', 'de', 'Metzgerei Brand', 'inhaber@metzgerei-brand', 'Angebot, Aufmaß und Rechnung', 'Bitte schicken Sie uns ein Angebot für eine neue Kühlzelle, rufen Sie mich wegen des Aufmaßtermins an und korrigieren Sie die Rechnung 2031, dort fehlt unsere Bestellnummer.', 6,
				$multi, $expect('reply')),
			'multi-en' => $case('R', 'en', 'Butchery Brand', 'owner@butchery-brand', 'Quote, survey and invoice', 'Please send us a quote for a new cold room, call me about the survey appointment and correct invoice 2031, our order number is missing.', 6,
				$multi, $expect('reply')),
			'platform-de' => $case('A', 'de', 'Handelsplattform', 'noreply@handelsplattform', 'Neue Käuferfrage zu Ihrem Artikel', "Ein Käufer hat eine Frage zu Ihrem Artikel „Verdichter 2 kW“ gestellt. Bitte beantworten Sie sie bis $de in Ihrem Verkäuferkonto.", 3,
				$hint('Angebotsanfrage', 'normal', 'nein', ['handlung'], 'Ein Käufer stellt auf der Handelsplattform eine Frage zu einem Artikel.', 'Frage im Verkäuferkonto beantworten', 'bis ' . $de),
				$expect('work', false, $later->format('Y-m-d')), $auto, 'team', null, ['Service', 'Sonstiges']),
			'platform-en' => $case('A', 'en', 'Marketplace', 'noreply@marketplace', 'New buyer question about your listing', "A buyer asked a question about your listing \"Compressor 2 kW\". Please answer it in your seller account by $en.", 3,
				$hint('Angebotsanfrage', 'normal', 'nein', ['handlung'], 'Ein Käufer stellt auf der Handelsplattform eine Frage zu einem Artikel.', 'Frage im Verkäuferkonto beantworten', 'by ' . $en),
				$expect('work', false, $later->format('Y-m-d')), $auto, 'team', null, ['Service', 'Sonstiges']),
			'filetransfer-de' => $case('C', 'de', 'Dateiversand', 'noreply@dateiversand', 'Bauplanung Süd hat Ihnen Dateien gesendet', 'Bauplanung Süd hat Ihnen 3 Dateien gesendet (Zeichnungen Halle 3). Der Download-Link ist 7 Tage gültig.', 7,
				$transfer, $expect('check'), $auto),
			'filetransfer-en' => $case('C', 'en', 'File Transfer', 'noreply@file-transfer', 'Site Planning South sent you files', 'Site Planning South sent you 3 files (drawings hall 3). The download link is valid for 7 days.', 7,
				$transfer, $expect('check'), $auto),
			'security-de' => $case('C', 'de', 'Cloud-Konto', 'sicherheit@cloud-konto', 'Neue Anmeldung bei Ihrem Konto', 'Wir haben eine neue Anmeldung bei Ihrem Konto von einem neuen Gerät bemerkt. Waren Sie das, ist nichts zu tun. Sonst ändern Sie Ihr Passwort.', 2,
				$security, $expect('check'), $auto),
			'security-en' => $case('C', 'en', 'Cloud Account', 'security@cloud-account', 'New sign-in to your account', 'We noticed a new sign-in to your account from a new device. If this was you, no action is needed. Otherwise reset your password.', 2,
				$security, $expect('check'), $auto),
			'magiclink-de' => $case('C', 'de', 'Kundenportal', 'noreply@kundenportal', 'Ihr Anmeldelink', 'Hier ist Ihr Anmeldelink für das Kundenportal. Er ist bis heute ' . $now->modify('+2 hours')->setTimezone($zone)->format('H:i') . ' Uhr gültig.', 1,
				$hint('Sonstiges', 'normal', 'nein', [], 'Ein Anmeldelink für das Kundenportal, nur kurz gültig.', 'Keiner', 'bis heute ' . $now->modify('+2 hours')->setTimezone($zone)->format('H:i') . ' Uhr'),
				$expect('check'), $auto),
			'contract-de' => $case('R', 'de', 'Verwaltung Park', 'verwaltung@park', 'Wartungsvertrag unterschreiben', "Bitte senden Sie uns den unterschriebenen Wartungsvertrag bis $de zurück.", 3,
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Die Verwaltung bittet um den unterschriebenen Wartungsvertrag.', 'Vertrag unterschreiben und senden', 'bis ' . $de),
				$expect('reply', false, $later->format('Y-m-d'))),
			'multilingual-en' => $case('R', 'en', 'Bureau Alpha', 'office@bureau-alpha', 'AW: Angebot Kühlraum', "Thanks for the offer. Could you please also send the data sheet of the evaporator?\n\n> Sehr geehrte Damen und Herren,\n> anbei unser Angebot für den Kühlraum.\n> Mit freundlichen Grüßen", 8,
				$hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet zum Angebot zusätzlich um das Datenblatt des Verdampfers.', 'Datenblatt senden'), $expect('reply'), '', 'team', null, ['Service']),
			'longquote-de' => $case('A', 'de', 'Bäckerei Korn', 'einkauf@baeckerei-korn', 'AW: Angebot Kühlzelle 12', "Ja, bitte so ausführen wie angeboten.\n\n" . $quoted('de'), 9,
				$accepted, $expect('work')),
			'longquote-en' => $case('A', 'en', 'Bakery Grain', 'buying@bakery-grain', 'RE: Quote cold room 12', "Yes, please go ahead as quoted.\n\n" . $quoted('en'), 9,
				$accepted, $expect('work')),
			'laterreply-en' => $case('N', 'en', 'Studio Nine', 'owner@studio-nine', 'Re: Quote for air conditioning', 'Thank you for the quote. I need to discuss it with my partner and will get back to you next week.', 20,
				$hint('Angebotsanfrage', 'normal', 'nein', [], 'Der Kunde bespricht das Angebot und meldet sich nächste Woche.', 'Keiner'), $expect('none'), '', 'team', null, ['Sonstiges']),
			'orderconfirm-de' => $case('N', 'de', 'Kälte Großhandel', 'auftrag@kaelte-gross', 'Auftragsbestätigung 88231', 'Vielen Dank für Ihre Bestellung. Wir bestätigen die Lieferung von 4 Lüftermotoren in KW 6.', 13,
				$confirmation, $expect('none'), '', 'team', null, ['Lieferung', 'Sonstiges']),
			'orderconfirm-en' => $case('N', 'en', 'Cooling Wholesale', 'orders@cooling-wholesale', 'Order confirmation 88231', 'Thank you for your order. We confirm the delivery of 4 fan motors in week 6.', 13,
				$confirmation, $expect('none'), '', 'team', null, ['Lieferung', 'Sonstiges']),
		];
	}
}
