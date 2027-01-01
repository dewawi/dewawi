<?php

/**
 * Synthetic mail data for trying the inbox in a test installation without any paid AI call (trial guide): a standalone
 * tenant "Demo (künstlich)" with its own account demo-mail, a team and a personal mailbox, synthetic messages and their
 * AI hints of instruction version 5, written through the real check of a message (Mail_Model_Inbox::analyse(),
 * Mail_Service_AiWorker::now()) with a stand-in inside this process. Nothing leaves the process.
 *   APPLICATION_ENV=<section> php tests/mail/demo.php create --test-installation=<database name>
 *   APPLICATION_ENV=<section> php tests/mail/demo.php status --test-installation=<database name>
 *   APPLICATION_ENV=<section> php tests/mail/demo.php remove --test-installation=<database name>
 * Refused with APPLICATION_ENV production or unset, and unless --test-installation names the database of that section of
 * configs/database.ini. create asks for the password of demo-mail at a hidden prompt (rules of DEEC_Password). The AI
 * access of the demo tenant holds a marker that is no key and cannot be opened (Mail_Service_Ai::provider() gives none),
 * so "Jetzt prüfen", the cron and the key test send nothing. remove deletes the demo tenant with all its rows and files.
 * Output: identifiers and counts only, never content or the password.
 */
final class MailDemo
{
	public const COMPANY = 'Demo (künstlich)';
	public const EMAIL = 'mandant@demo.invalid';
	public const USERNAME = 'demo-mail';
	public const DOMAIN = 'demo.invalid';
	// Stored as the "key" of the demo tenant's AI access: not in the format of DEEC_Mail_Credentials, so it never opens.
	public const MARKER = 'dewawi-mail-demo-no-key';

	private ?int $client = null;
	private ?int $user = null;

	public function __construct(private Zend_Db_Adapter_Abstract $db, private string $base) {}

	/** Only a test installation named as such. @throws DomainException */
	public static function guard(?string $environment, ?string $configured, ?string $named): void
	{
		if ($environment === null || $environment === '' || $environment === 'production') throw new DomainException('Refused: set APPLICATION_ENV to the section of the test installation (never production).');
		if ($configured === null || $configured === '' || $named === null || !hash_equals($configured, $named)) throw new DomainException('Refused: --test-installation must name the database of this section.');
	}

	/** The demo tenant, or null; a tenant with the demo name but other data is refused. @throws DomainException */
	public function tenant(): ?int
	{
		$ids = array_map('intval', $this->db->fetchCol('SELECT id FROM client WHERE company = ? AND email = ?', [self::COMPANY, self::EMAIL]));
		if (!$ids) return null;
		if (count($ids) > 1) throw new DomainException('Refused: more than one tenant carries the demo marker.');
		$id = $ids[0];
		$row = $this->db->fetchRow('SELECT parentid FROM client WHERE id = ?', [$id]);
		$foreignUsers = (int)$this->db->fetchOne('SELECT COUNT(*) FROM user WHERE clientid = ? AND NOT (username <=> ? AND email <=> ?)', [$id, self::USERNAME, self::USERNAME . '@' . self::DOMAIN]);
		$foreignBoxes = (int)$this->db->fetchOne('SELECT COUNT(*) FROM mailbox WHERE clientid = ? AND address NOT LIKE ?', [$id, '%@' . self::DOMAIN]);
		$children = (int)$this->db->fetchOne('SELECT COUNT(*) FROM client WHERE parentid = ?', [$id]);
		if ((int)$row['parentid'] !== 0 || $foreignUsers || $foreignBoxes || $children) throw new DomainException('Refused: the demo tenant holds data that is not from this tool.');
		return $id;
	}

	/** Counts of the demo tenant. */
	public function status(): array
	{
		$id = $this->tenant();
		if ($id === null) return ['tenant' => null];
		return ['tenant' => $id, 'account' => (int)$this->db->fetchOne('SELECT id FROM user WHERE clientid = ? AND username = ?', [$id, self::USERNAME]) ?: null,
			'mailboxes' => (int)$this->db->fetchOne('SELECT COUNT(*) FROM mailbox WHERE clientid = ?', [$id]), 'messages' => (int)$this->db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE clientid = ?', [$id]),
			'checked' => (int)$this->db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = ? AND state = 'done'", [$id])];
	}

	/**
	 * Creates the demo tenant, its account (password at least DEEC_Password::MIN_LENGTH characters, stored as a hash only),
	 * mailboxes, messages and AI hints, relative to $now. @throws DomainException when it exists or the password is refused
	 */
	public function create(#[\SensitiveParameter] string $password, DateTimeImmutable $now): array
	{
		if ($this->tenant() !== null) throw new DomainException('Refused: the demo tenant exists; run remove first.');
		if ($this->db->fetchOne('SELECT 1 FROM user WHERE username = ?', [self::USERNAME])) throw new DomainException('Refused: an account demo-mail exists that this tool did not create.');
		$error = DEEC_Password::policyError($password, [self::USERNAME, self::COMPANY, self::USERNAME . '@' . self::DOMAIN]);
		if ($error !== null) throw new DomainException('Refused: the password does not meet the rules (' . $error . ').');
		$stamp = gmdate('Y-m-d H:i:s', $now->getTimestamp());
		$this->db->beginTransaction();
		try {
			$this->db->insert('client', ['company' => self::COMPANY, 'email' => self::EMAIL, 'parentid' => 0, 'activated' => 1, 'deleted' => 0, 'created' => $stamp]);
			$this->client = (int)$this->db->lastInsertId();
			$this->db->insert('user', ['username' => self::USERNAME, 'password' => DEEC_Password::hash($password), 'name' => self::COMPANY, 'email' => self::USERNAME . '@' . self::DOMAIN,
				'clientid' => $this->client, 'admin' => 1, 'systemoperator' => 0, 'activated' => 1, 'deleted' => 0, 'created' => $stamp]);
			$this->user = (int)$this->db->lastInsertId();
			// The settings the inbox needs, as a new tenant gets them (Admin_Model_Service_ClientInitializer: time zone and
			// languages), made by its administrator; nothing else of a tenant is needed to try the inbox.
			$this->actor();
			(new Admin_Model_DbTable_Config())->addConfig(['timezone' => 'Europe/Berlin', 'language' => 'de_DE'], $this->client);
			foreach ([['code' => 'de_DE', 'name' => 'Deutsch'], ['code' => 'en_US', 'name' => 'Englisch']] as $language) (new Admin_Model_DbTable_Language())->addLanguage($language, $this->client);
			$this->db->insert('permission', ['userid' => $this->user, 'clientid' => $this->client, 'deleted' => 0, 'created' => $stamp, 'default' => json_encode(['index' => ['view']]),
				'contacts' => json_encode(['contact' => ['add', 'edit', 'view']]), 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
			$this->db->insert('mailaiaccess', ['clientid' => $this->client, 'enabled' => 1, 'dailylimit' => 200, 'credential' => self::MARKER, 'created' => $stamp, 'modified' => $stamp, 'modifiedby' => 0]);
			$boxes = ['team' => $this->mailbox('Demo Team (künstlich)', 'team@' . self::DOMAIN, 'shared', $stamp), 'own' => $this->mailbox('Demo persönlich (künstlich)', self::USERNAME . '@' . self::DOMAIN, 'personal', $stamp)];
			$contact = $this->contact($stamp);
			$this->db->commit();
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
		// Messages and checks each in their own transactions (Mail_Service_Import, Mail_Model_Inbox::analyse()).
		$ids = $this->messages($boxes, $now);
		$checked = $this->check($ids, $now);
		$this->confirm($ids['confirmed'], $now);
		$this->wait($ids['commitment']);
		return ['tenant' => $this->client, 'account' => $this->user, 'mailboxes' => array_values($boxes), 'contact' => $contact, 'messages' => count($ids), 'checked' => $checked];
	}

	/** Deletes the demo tenant: every row of it in each table with a tenant column, then its files. @throws DomainException */
	public function remove(): array
	{
		$id = $this->tenant();
		if ($id === null) return ['tenant' => null, 'rows' => 0];
		$tables = $this->db->fetchCol("SELECT c.table_name FROM information_schema.columns c JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name"
			. " WHERE c.table_schema = DATABASE() AND c.column_name = 'clientid' AND t.table_type = 'BASE TABLE' ORDER BY c.table_name");
		$rows = 0;
		$this->db->beginTransaction();
		try {
			// Rows another row of the tenant still refers to (a foreign key) go in a later pass.
			for ($pass = 0, $left = $tables; $left && $pass < 10; $pass++) {
				$failed = [];
				foreach ($left as $table) {
					try { $rows += $this->db->delete($table, $this->db->quoteInto('clientid = ?', $id)); }
					catch (Zend_Db_Exception $exception) {
						if ((int)($exception->getPrevious()?->errorInfo[1] ?? 0) !== 1451) throw $exception;
						$failed[] = $table;
					}
				}
				if (count($failed) === count($left)) break;
				$left = $failed;
			}
			if ($left) throw new RuntimeException('Rows of the demo tenant are still referenced: ' . implode(', ', $left));
			$rows += $this->db->delete('client', $this->db->quoteInto('id = ?', $id));
			$this->db->commit();
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
		return ['tenant' => $id, 'rows' => $rows, 'files' => $this->files($id)];
	}

	// The private mail files of the tenant (files/mail/<tenant directory>), never through a link.
	private function files(int $id): int
	{
		$root = realpath($this->base . '/files/mail');
		$dir = $root ? $root . '/' . (new DEEC_Directory())->getShortUrl($id) : null;
		if ($dir === null || !is_dir($dir) || is_link($dir) || realpath($dir) !== $dir) return 0;
		$count = 0;
		$items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($items as $item) {
			if ($item->isLink()) throw new RuntimeException('Refused: a link in the demo files.');
			if ($item->isDir()) rmdir($item->getPathname());
			else { unlink($item->getPathname()); $count++; }
		}
		rmdir($dir);
		return $count;
	}

	private function mailbox(string $name, string $address, string $type, string $stamp): int
	{
		$this->db->insert('mailbox', ['clientid' => $this->client, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $type === 'personal' ? $this->user : null,
			'aimode' => 'manual', 'syncenabled' => 0, 'created' => $stamp]);
		$id = (int)$this->db->lastInsertId();
		$this->db->insert('mailboxuser', ['clientid' => $this->client, 'mailboxid' => $id, 'userid' => $this->user, 'canwork' => $type === 'shared' ? 1 : 0, 'created' => $stamp]);
		foreach (['INBOX' => 'inbox', 'Sent' => 'sent'] as $folder => $role) $this->db->insert('mailfolder', ['clientid' => $this->client, 'mailboxid' => $id, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/',
			'uidvalidity' => 1, 'uidnext' => 1, 'servercount' => 0, 'pendingcount' => 0, 'syncstatus' => 'ok', 'created' => $stamp]);
		return $id;
	}

	// A known contact with a phone number, so its call back request shows the number.
	private function contact(string $stamp): int
	{
		$this->db->insert('contact', ['clientid' => $this->client, 'catid' => 0, 'contactid' => 1, 'name1' => 'Kälte Nord (künstlich)', 'created' => $stamp, 'createdby' => $this->user, 'deleted' => 0]);
		$id = (int)$this->db->lastInsertId();
		$this->db->insert('email', ['clientid' => $this->client, 'module' => 'contacts', 'controller' => 'contact', 'parentid' => $id, 'email' => 'service@kaelte-nord.' . self::DOMAIN, 'password' => '', 'created' => $stamp, 'deleted' => 0]);
		$this->db->insert('phone', ['clientid' => $this->client, 'module' => 'contacts', 'controller' => 'contact', 'parentid' => $id, 'type' => 'phone', 'phone' => '+49 30 1234', 'ordering' => 1, 'created' => $stamp, 'deleted' => 0]);
		return $id;
	}

	/**
	 * The name of the next working day after the day $received has in $zone ("bis Freitag" a day after Thursday, "bis Montag"
	 * after Friday): never the weekday of the message itself, which names no day (Mail_Service_Deadline::resolve()).
	 */
	public static function weekday(DateTimeImmutable $received, DateTimeZone $zone): string
	{
		$day = $received->setTimezone($zone)->modify('+1 day');
		while ((int)$day->format('N') > 5) $day = $day->modify('+1 day');
		return ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag'][(int)$day->format('N') - 1];
	}

	/**
	 * The synthetic cases: mailbox, sender, subject, text, hours before $now (or a fixed time), extra headers, folder and the
	 * AI answer of the stand-in (null: not checked). Deadlines are words of the text, as the check requires.
	 */
	private function cases(DateTimeImmutable $now): array
	{
		$hint = static fn(string $category, string $priority, string $reply, array $kinds, string $summary, string $next, string $deadline = '') => ['category' => $category, 'priority' => $priority,
			'reply' => $reply, 'reply_kind' => $kinds, 'summary' => '[Demo] ' . $summary, 'next_step' => $next, 'deadline' => $deadline];
		$year = (int)$now->format('Y');
		$december = new DateTimeImmutable($year . '-12-29 09:00:00', new DateTimeZone('UTC'));
		if ($december > $now) $december = $december->modify('-1 year');
		$list = "List-Id: <aktuell.newsletter." . self::DOMAIN . ">\r\nList-Unsubscribe: <mailto:abmelden@newsletter." . self::DOMAIN . ">";
		// Days relative to now in the tenant's time zone, as the deadline words of the cases of what is due today name them.
		$zone = Mail_Service_Deadline::zone($this->db, (int)$this->client);
		$on = static fn(int $days, string $format = 'd.m.Y') => $now->setTimezone($zone)->modify(($days >= 0 ? '+' : '') . $days . ' days')->format($format);
		$urgent = static fn(string $market, string $hall) => ['team', 'Markt ' . $market, 'technik@markt-' . strtolower($market) . '.' . self::DOMAIN, 'Störung ' . $hall,
			'Die Anlage in ' . $hall . ' meldet eine Störung. Bitte melden Sie sich.', 2, '', 'INBOX', $hint('Service', 'dringend', 'ja', ['rueckruf'], 'Eine Anlage meldet eine Störung.', 'Techniker anrufen')];
		return [
			'overdue' => ['team', 'Planungsbüro West', 'planung@west.' . self::DOMAIN, 'Angebot Kälteanlage', 'Bitte senden Sie uns das Angebot bis morgen.', 72, '', 'INBOX',
				$hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich'], 'Das Planungsbüro bittet um ein Angebot für eine Kälteanlage.', 'Angebot schreiben', 'bis morgen')],
			'today' => ['team', 'Bauleitung Süd', 'bauleitung@sued.' . self::DOMAIN, 'Unterlagen für die Abnahme', 'Wir brauchen die Prüfprotokolle heute bis 16 Uhr.', 2, '', 'INBOX',
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Die Bauleitung braucht die Prüfprotokolle für die Abnahme.', 'Protokolle senden', 'heute bis 16 Uhr')],
			'urgent' => ['team', 'Markt Ost', 'technik@markt-ost.' . self::DOMAIN, 'Störung Kühlraum', 'Der Kühlraum erreicht seit heute früh keine Temperatur mehr. Bitte melden Sie sich.', 1, '', 'INBOX',
				$hint('Service', 'dringend', 'ja', ['rueckruf', 'schriftlich'], 'Der Kühlraum eines Marktes ist gestört.', 'Techniker einplanen')],
			'written' => ['team', 'Einkauf Nord', 'einkauf@nord.' . self::DOMAIN, 'Lieferzeit Verdampfer', 'Wie lange ist die Lieferzeit für zwei Verdampfer der Baureihe aus Ihrem Katalog?', 5, '', 'INBOX',
				$hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich'], 'Der Einkauf fragt nach der Lieferzeit für zwei Verdampfer.', 'Lieferzeit nennen')],
			'callback' => ['team', 'Kälte Nord', 'service@kaelte-nord.' . self::DOMAIN, 'Rückruf zur Wartung', 'Bitte rufen Sie uns wegen des Wartungstermins zurück.', 4, '', 'INBOX',
				$hint('Service', 'normal', 'ja', ['rueckruf'], 'Der Kunde bittet um einen Rückruf wegen des Wartungstermins.', 'Zurückrufen')],
			'callback-unknown' => ['team', 'Hausverwaltung Mitte', 'verwaltung@mitte.' . self::DOMAIN, 'Bitte um Rückruf', 'Können Sie mich zurückrufen? Es geht um die Anlage im Keller.', 6, '', 'INBOX',
				$hint('Service', 'normal', 'ja', ['rueckruf'], 'Die Hausverwaltung bittet um einen Rückruf zur Anlage im Keller.', 'Zurückrufen')],
			'action' => ['team', 'Großhandel Portal', 'bestellung@portal.' . self::DOMAIN, 'Bestellung im Portal bestätigen', 'Bitte bestätigen Sie die Bestellung 4711 in unserem Lieferantenportal.', 8, '', 'INBOX',
				$hint('Bestellung', 'normal', 'ja', ['handlung'], 'Eine Bestellung ist im Lieferantenportal zu bestätigen.', 'Im Portal bestätigen')],
			'internal' => ['team', 'Montage Team', 'montage@team.' . self::DOMAIN, 'Wer übernimmt die Wartung?', 'Bitte klärt intern, wer die Wartung bei Markt Ost übernimmt.', 9, '', 'INBOX',
				$hint('Sonstiges', 'normal', 'nein', ['intern'], 'Intern ist zu klären, wer eine Wartung übernimmt.', 'Zuständigkeit klären')],
			'several' => ['team', 'Bäckerei Ring', 'inhaber@baeckerei-ring.' . self::DOMAIN, 'Angebot und Termin', 'Bitte schicken Sie ein Angebot und rufen Sie mich für einen Termin an.', 10, '', 'INBOX',
				$hint('Angebotsanfrage', 'normal', 'ja', ['rueckruf', 'schriftlich'], 'Der Kunde möchte ein Angebot und einen Anruf für einen Termin.', 'Angebot schreiben und anrufen')],
			'weekday' => ['team', 'Architekt Feld', 'buero@feld.' . self::DOMAIN, 'Pläne zur Prüfung', 'Bitte prüfen Sie die Pläne und geben Sie uns bis ' . ($weekday = self::weekday($now->modify('-3 hours'), $zone)) . ' Bescheid.', 3, '', 'INBOX',
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Der Architekt bittet um Prüfung der Pläne.', 'Pläne prüfen', 'bis ' . $weekday)],
			'vague' => ['team', 'Stadtwerke', 'kunden@stadtwerke.' . self::DOMAIN, 'Zählerstand', 'Bitte melden Sie uns zeitnah den Zählerstand.', 12, '', 'INBOX',
				$hint('Sonstiges', 'normal', 'ja', ['schriftlich'], 'Die Stadtwerke bitten um den Zählerstand.', 'Zählerstand melden', 'zeitnah')],
			'confirmed' => ['team', 'Hotel am See', 'technik@hotel-see.' . self::DOMAIN, 'Wartungsvertrag verlängern', 'Bitte senden Sie uns den neuen Vertrag bis zum 20. des Monats.', 20, '', 'INBOX',
				$hint('Service', 'normal', 'ja', ['schriftlich'], 'Das Hotel möchte den Wartungsvertrag verlängern.', 'Vertrag senden', 'bis zum 20. des Monats')],
			'yearend' => ['team', 'Brauerei Tal', 'einkauf@brauerei-tal.' . self::DOMAIN, 'Angebot Kühlzelle', 'Wir benötigen Ihr Angebot bis 5. Januar.', $december, '', 'INBOX',
				$hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich'], 'Die Brauerei braucht ein Angebot für eine Kühlzelle.', 'Angebot schreiben', 'bis 5. Januar')],
			'commitment' => ['team', 'Spedition Weit', 'dispo@weit.' . self::DOMAIN, 'Liefertermin', 'Wir liefern die Ware bis Freitag.', 7, '', 'INBOX',
				$hint('Lieferung', 'normal', 'nein', [], 'Die Spedition kündigt die Lieferung an.', 'Keiner')],
			'unclear' => ['team', 'Unbekannt', 'info@unbekannt.' . self::DOMAIN, 'Ihre Anfrage', 'Wie besprochen anbei.', 11, '', 'INBOX',
				$hint('Unklar', 'unklar', 'unklar', [], 'Der Inhalt ist ohne Zusammenhang nicht klar.', 'Prüfen')],
			'unchecked' => ['team', 'Neukunde Hafen', 'kontakt@hafen.' . self::DOMAIN, 'Erste Anfrage', 'Wir suchen einen Partner für die Wartung unserer Kühlanlagen.', 1, '', 'INBOX', null],
			'replied' => ['team', 'Metzgerei Eck', 'laden@metzgerei-eck.' . self::DOMAIN, 'Frage zur Rechnung', 'Können Sie mir die Rechnung noch einmal schicken?', 30, '', 'INBOX',
				$hint('Buchhaltung', 'normal', 'ja', ['schriftlich'], 'Der Kunde bittet um eine Kopie der Rechnung.', 'Rechnung senden')],
			'reply-sent' => ['team', 'Demo Team', 'team@' . self::DOMAIN, 'AW: Frage zur Rechnung', 'Anbei die Rechnung als Kopie.', 28, "In-Reply-To: <replied@" . self::DOMAIN . ">", 'Sent', null],
			'own' => ['team', 'Demo Team', 'team@' . self::DOMAIN, 'Angebot Wartung', 'Anbei unser Angebot für die Wartung.', 50, '', 'Sent', null],
			'answer' => ['team', 'Kunde Berg', 'einkauf@berg.' . self::DOMAIN, 'AW: Angebot Wartung', 'Danke, wir nehmen das Angebot an.', 3, "In-Reply-To: <own@" . self::DOMAIN . ">", 'INBOX',
				$hint('Bestellung', 'normal', 'nein', [], 'Der Kunde nimmt das Angebot an.', 'Auftrag anlegen')],
			'report' => ['team', 'Mail Delivery System', 'mailer-daemon@relay.' . self::DOMAIN, 'Unzustellbar: Angebot Wartung', '', 2, 'report', 'INBOX', null],
			'news-1' => ['team', 'Aktuell Newsletter', 'news@newsletter.' . self::DOMAIN, 'Winterausgabe', 'Neuigkeiten und Angebote des Monats.', 26, $list, 'INBOX',
				$hint('Werbung', 'normal', 'nein', [], 'Ein Newsletter mit Angeboten.', 'Keiner')],
			'news-2' => ['team', 'Aktuell Newsletter', 'news@newsletter.' . self::DOMAIN, 'Messekalender', 'Die Termine der nächsten Messen.', 25, $list, 'INBOX',
				$hint('Werbung', 'normal', 'nein', [], 'Ein Newsletter mit Messeterminen.', 'Keiner')],
			'news-3' => ['team', 'Aktuell Newsletter', 'news@newsletter.' . self::DOMAIN, 'Sonderaktion', 'Nur diese Woche: Rabatt auf Ersatzteile.', 24, $list, 'INBOX',
				$hint('Werbung', 'normal', 'nein', [], 'Eine Werbeaktion für Ersatzteile.', 'Keiner')],
			// What is to be done today (block 1 of 1.3.4): four more urgent matters without a day beside "urgent", so the
			// obligation of today ("today") must come before urgency without a day among the first five; sign-in notices whose
			// link or code ends at a time of a day (no task, their notice to check; a code never goes to the AI, Mail_Service_Ai::secret()); a pickup the carrier moved by a reply to it
			// (the new day counts), one whose day passed without news (its state to check), and a request sent through a list.
			'urgent-2' => $urgent('West', 'Halle 2'), 'urgent-3' => $urgent('Nord', 'Halle 3'), 'urgent-4' => $urgent('Süd', 'Halle 4'), 'urgent-5' => $urgent('Mitte', 'Halle 5'),
			'signin-link' => ['team', 'Kundenportal', 'noreply@portal-konto.' . self::DOMAIN, 'Ihr Anmeldelink', 'Ihr Anmeldelink ist gültig bis ' . $on(-1) . ' 10:15 Uhr.', 30,
				'Auto-Submitted: auto-generated', 'INBOX', $hint('Buchhaltung', 'normal', 'nein', ['handlung'], 'Ein Anmeldelink für das Kundenportal.', 'Link verwenden', 'gültig bis ' . $on(-1) . ' 10:15')],
			'signin-code' => ['team', 'Kundenportal', 'noreply@portal-konto.' . self::DOMAIN, 'Neue Anmeldung: Ihr Bestätigungscode', 'Ihr Bestätigungscode ist heute bis 23:45 Uhr gültig.', 1,
				'Auto-Submitted: auto-generated', 'INBOX', null],
			'pickup' => ['team', 'Spedition Ring', 'dispo@spedition-ring.' . self::DOMAIN, 'Abholung Palette 12', 'Wir holen die Palette am ' . $on(-2) . ' zwischen 10 und 12 Uhr ab. Bitte bereitstellen.', 96, '', 'INBOX',
				$hint('Lieferung', 'normal', 'nein', ['handlung'], 'Die Spedition kündigt die Abholung einer Palette an.', 'Palette bereitstellen', 'am ' . $on(-2))],
			'pickup-moved' => ['team', 'Spedition Ring', 'dispo@spedition-ring.' . self::DOMAIN, 'AW: Abholung Palette 12', 'Die Abholung verschiebt sich auf den ' . $on(3) . '.', 30,
				'In-Reply-To: <pickup@' . self::DOMAIN . '>', 'INBOX', $hint('Lieferung', 'normal', 'nein', ['handlung'], 'Die Abholung der Palette ist verschoben.', 'Palette zum neuen Termin bereitstellen', 'auf den ' . $on(3))],
			'pickup-stale' => ['team', 'Spedition Ring', 'dispo@spedition-ring.' . self::DOMAIN, 'Abholung Kühlgeräte', 'Wir holen die Kühlgeräte am ' . $on(-1) . ' zwischen 8 und 10 Uhr ab.', 72, '', 'INBOX',
				$hint('Lieferung', 'normal', 'nein', ['handlung'], 'Die Spedition kündigt die Abholung der Kühlgeräte an.', 'Kühlgeräte bereitstellen', 'am ' . $on(-1))],
			'request-list' => ['team', 'Anfrageportal', 'anfragen@portal-anfragen.' . self::DOMAIN, 'Anfrage: Angebot für drei Verdampfer', 'Ein Interessent bittet über das Portal um ein Angebot für drei Verdampfer.', 20,
				'List-Id: <anfragen.portal-anfragen.' . self::DOMAIN . '>', 'INBOX', $hint('Angebotsanfrage', 'normal', 'ja', ['schriftlich'], 'Ein Interessent bittet um ein Angebot.', 'Angebot schreiben')],
			'own-written' => ['own', 'Kälte Nord', 'service@kaelte-nord.' . self::DOMAIN, 'Ersatzteilliste', 'Können Sie uns die Ersatzteilliste für die Anlage schicken?', 96, '', 'INBOX', null],
			'own-urgent' => ['own', 'Kunde Turm', 'chef@turm.' . self::DOMAIN, 'Anlage ausgefallen', 'Unsere Anlage ist ausgefallen, bitte dringend melden.', 1, '', 'INBOX', null],
			'own-news' => ['own', 'Fachverlag', 'abo@fachverlag.' . self::DOMAIN, 'Ihre Fachzeitschrift', 'Die neue Ausgabe ist erschienen.', 30, "List-Id: <abo.fachverlag." . self::DOMAIN . ">", 'INBOX', null],
		];
	}

	/** Imports the cases (Mail_Service_Import); returns case => message id. */
	private function messages(array $boxes, DateTimeImmutable $now): array
	{
		$import = new Mail_Service_Import($this->db);
		$ids = [];
		$uid = 0;
		foreach ($this->cases($now) as $key => [$box, $name, $address, $subject, $text, $when, $headers, $folder]) {
			$time = $when instanceof DateTimeImmutable ? $when : $now->modify('-' . $when . ' hours');
			$to = $box === 'team' ? 'team@' . self::DOMAIN : self::USERNAME . '@' . self::DOMAIN;
			$head = "From: $name <$address>\r\nTo: <" . ($folder === 'Sent' ? 'kunde@' . self::DOMAIN : $to) . ">\r\nSubject: [Demo] $subject\r\nMessage-ID: <$key@" . self::DOMAIN . ">\r\n"
				. 'Date: ' . gmdate('D, d M Y H:i:s +0000', $time->getTimestamp()) . "\r\nMIME-Version: 1.0\r\n";
			$raw = $headers === 'report'
				? $head . "Content-Type: multipart/report; report-type=delivery-status; boundary=\"r\"\r\n\r\n--r\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nDie Nachricht konnte nicht zugestellt werden.\r\n"
					. "--r\r\nContent-Type: message/delivery-status\r\n\r\nReporting-MTA: dns; relay." . self::DOMAIN . "\r\n\r\nFinal-Recipient: rfc822; kunde@" . self::DOMAIN . "\r\nAction: failed\r\nStatus: 5.1.1\r\n\r\n"
					. "--r\r\nContent-Type: text/rfc822-headers\r\n\r\nMessage-ID: <own@" . self::DOMAIN . ">\r\nSubject: [Demo] Angebot Wartung\r\n\r\n--r--\r\n"
				: $head . ($headers !== '' ? $headers . "\r\n" : '') . "Content-Type: text/plain; charset=utf-8\r\n\r\n[Demo] $text\r\n";
			$ids[$key] = (int)$import->import($this->client, $boxes[$box], $raw, ['type' => 'imap', 'folder' => $folder, 'uidvalidity' => 1, 'uid' => ++$uid, 'arrival' => true, 'seen' => $folder === 'Sent'])['id'];
		}
		return $ids;
	}

	/** Checks each case with an answer as the demo account would with "Jetzt prüfen", answered by the stand-in. */
	private function check(array $ids, DateTimeImmutable $now): int
	{
		$answers = array_filter(array_map(static fn(array $case) => $case[8], $this->cases($now)));
		$this->actor();
		$inbox = new Mail_Model_Inbox();
		$worker = new Mail_Service_AiWorker($this->db);
		$demo = $this->client;
		$done = 0;
		foreach ($answers as $key => $answer) {
			$inbox->analyse($ids[$key], false);
			// The AI of the demo: answers the check with the scripted result of its case, inside this process.
			$provider = new class($answer) implements DEEC_Ai_Provider {
				public function __construct(private array $answer) {}
				public function structured(string $instruction, string $content, array $schema, int $maxTokens): array { return ['status' => 'ok', 'data' => $this->answer, 'usage' => ['input' => 0, 'output' => 0]]; }
				public function model(): string { return Mail_Service_Ai::MODEL; }
			};
			$done += $worker->now($demo, $this->user, $ids[$key], static fn(int $client, array $access): ?DEEC_Ai_Provider => $client === $demo ? $provider : null) === 'done' ? 1 : 0;
		}
		return $done;
	}

	// A deadline people confirmed: the AI words name no day, a person set the 20th of next month.
	private function confirm(int $id, DateTimeImmutable $now): void
	{
		$zone = Mail_Service_Deadline::zone($this->db, $this->client);
		$this->actor();
		$message = (new Mail_Model_Inbox())->message($id);
		$follow = new Mail_Service_Follow($zone, $this->db);
		$month = $now->setTimezone($zone)->modify('first day of next month');
		$follow->change($message, 'deadline', $month->setDate((int)$month->format('Y'), (int)$month->format('m'), 20)->format('Y-m-d'), (int)($follow->state($message)['matter']['revision'] ?? 0));
	}

	// A message people wait on: the carrier announced the delivery, someone set "waiting on the supplier".
	private function wait(int $id): void
	{
		$this->actor();
		$message = (new Mail_Model_Inbox())->message($id);
		$follow = new Mail_Service_Follow(Mail_Service_Deadline::zone($this->db, $this->client), $this->db);
		$follow->change($message, 'need', 'waiting', (int)($follow->state($message)['matter']['revision'] ?? 0), 'supplier');
	}

	// The demo account as the signed-in user of this process.
	private function actor(): void
	{
		Zend_Auth::getInstance()->getStorage()->write((object)['id' => $this->user, 'clientid' => $this->client]);
		Zend_Registry::set('User', $this->db->fetchRow('SELECT id, name, clientid, admin, systemoperator, activated, deleted FROM user WHERE id = ?', [$this->user]));
		Zend_Registry::set('Client', ['id' => $this->client, 'parentid' => 0, 'modules' => []]);
		Zend_Registry::set('Config', ['timezone' => Mail_Service_Deadline::zone($this->db, $this->client)->getName()]);
	}

	/** Command line: create, status or remove. */
	public static function main(array $argv, string $root): int
	{
		$command = $argv[1] ?? '';
		$named = null;
		foreach (array_slice($argv, 2) as $argument) {
			if (!preg_match('/^--test-installation=(.+)$/D', $argument, $match)) { fwrite(STDERR, "Unknown argument; see the comment at the top of tests/mail/demo.php.\n"); return 2; }
			$named = $match[1];
		}
		if (!in_array($command, ['create', 'status', 'remove'], true)) { fwrite(STDERR, "Usage: APPLICATION_ENV=<section> php tests/mail/demo.php create|status|remove --test-installation=<database name>\n"); return 2; }
		try {
			$environment = getenv('APPLICATION_ENV') ?: null;
			$config = $environment && $environment !== 'production' && is_file($root . '/configs/database.ini') ? (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment) : null;
			self::guard($environment, $config ? (string)$config->resources->db->params->dbname : null, $named);
			$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
			$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
			Zend_Db_Table::setDefaultAdapter($db);
			Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
			$demo = new self($db, $root);
			$result = match ($command) {
				'status' => $demo->status(),
				'remove' => $demo->remove(),
				'create' => $demo->create(self::password(), new DateTimeImmutable('now', new DateTimeZone('UTC'))),
			};
			echo json_encode(['command' => $command] + $result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
			return 0;
		} catch (DomainException $refused) {
			fwrite(STDERR, $refused->getMessage() . "\n");
			return 1;
		}
	}

	// The password of demo-mail, typed twice at a hidden prompt of a terminal; never from arguments or the environment.
	private static function password(): string
	{
		if (!function_exists('posix_isatty') || !posix_isatty(STDIN)) throw new DomainException('Refused: run create in a terminal; the password is asked for at a hidden prompt.');
		$read = static function (string $prompt): string {
			fwrite(STDERR, $prompt);
			system('stty -echo');
			try { $line = fgets(STDIN); } finally { system('stty echo'); fwrite(STDERR, "\n"); }
			return rtrim((string)$line, "\r\n");
		};
		$password = $read('Password for demo-mail (at least ' . DEEC_Password::MIN_LENGTH . ' characters): ');
		if (!hash_equals($password, $read('Repeat the password: '))) throw new DomainException('Refused: the two entries differ.');
		return $password;
	}
}

if (PHP_SAPI === 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
	$root = dirname(__DIR__, 2);
	require_once $root . '/library/DEEC/UpdateMaintenance.php';
	error_reporting(E_ALL & ~E_DEPRECATED);
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class) use ($root): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
		if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Application' ? '' : 'modules/' . strtolower($parts[1]) . '/')
			. strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	exit(MailDemo::main($argv, $root));
} elseif (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
