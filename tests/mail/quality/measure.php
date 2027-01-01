<?php
require_once __DIR__ . '/corpus.php';

/**
 * The mail sorting quality measurement (docs/mail-quality.md): a standalone tenant of its own receives the labelled corpus
 * through the real import (Mail_Service_Import), the AI answers of its cases through the real check of a message with a
 * stand-in inside this process (Mail_Model_Inbox::analyse(), Mail_Service_AiWorker::now(), as tests/mail/demo.php), and
 * the decisions of people through Mail_Service_Follow. evaluate() only reads: it compares what the inbox shows with the
 * expected values. Nothing leaves the process; no AI call, no key. Cases with an AI answer and their twins without one
 * are in mailboxes of their own, so a series or a conversation of one never hides the other.
 */
final class MailQuality
{
	public const COMPANY = 'Qualität (künstlich)';
	public const EMAIL = 'mandant@quality.invalid';
	public const USERNAME = 'quality-mail';
	public const MARKER = 'dewawi-mail-quality-no-key';
	public const RANKS = [1 => 'due', 2 => 'urgent', 3 => 'reply', 4 => 'work', 5 => 'waiting', 6 => 'response', 7 => 'check'];

	private int $client;
	private int $user;
	private array $ids = [];

	public function __construct(private Zend_Db_Adapter_Abstract $db) {}

	/** Creates the tenant, its mailboxes and the corpus at $now; returns counts. @throws RuntimeException when a step fails */
	public function create(DateTimeImmutable $now, bool $answers = true): array
	{
		if ($this->db->fetchOne('SELECT 1 FROM client WHERE company = ? AND email = ?', [self::COMPANY, self::EMAIL])) throw new DomainException('Refused: the quality tenant exists.');
		$stamp = gmdate('Y-m-d H:i:s', $now->getTimestamp());
		$this->db->insert('client', ['company' => self::COMPANY, 'email' => self::EMAIL, 'parentid' => 0, 'activated' => 1, 'deleted' => 0, 'created' => $stamp]);
		$this->client = (int)$this->db->lastInsertId();
		$this->db->insert('user', ['username' => self::USERNAME, 'password' => DEEC_Password::hash(bin2hex(random_bytes(16))), 'name' => self::COMPANY, 'email' => self::USERNAME . '@' . MailQualityCorpus::DOMAIN,
			'clientid' => $this->client, 'admin' => 1, 'systemoperator' => 0, 'activated' => 1, 'deleted' => 0, 'created' => $stamp]);
		$this->user = (int)$this->db->lastInsertId();
		$this->actor();
		(new Admin_Model_DbTable_Config())->addConfig(['timezone' => 'Europe/Berlin', 'language' => 'de_DE'], $this->client);
		$this->db->insert('permission', ['userid' => $this->user, 'clientid' => $this->client, 'deleted' => 0, 'created' => $stamp, 'default' => json_encode(['index' => ['view']]),
			'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
		$this->db->insert('mailaiaccess', ['clientid' => $this->client, 'enabled' => 1, 'dailylimit' => 200, 'credential' => self::MARKER, 'created' => $stamp, 'modified' => $stamp, 'modifiedby' => 0]);
		$boxes = [];
		foreach (['team' => 'shared', 'team-nohint' => 'shared', 'own' => 'personal', 'own-nohint' => 'personal'] as $key => $type) $boxes[$key] = $this->mailbox($key, $type, $stamp);
		$zone = Mail_Service_Deadline::zone($this->db, $this->client);
		$cases = MailQualityCorpus::all($now, $zone);
		$import = new Mail_Service_Import($this->db);
		$uid = 0;
		foreach ($cases as $key => $case) {
			$box = $boxes[$case['box'] . ($case['twin'] !== null ? '-nohint' : '')];
			$address = $this->db->fetchOne('SELECT address FROM mailbox WHERE id = ?', [$box]);
			$time = $now->modify('-' . $case['hours'] . ' hours');
			$raw = 'From: ' . $case['name'] . ' <' . $case['address'] . ">\r\nTo: <$address>\r\nSubject: " . $case['subject'] . "\r\nMessage-ID: <$key@" . MailQualityCorpus::DOMAIN . ">\r\n"
				. 'Date: ' . gmdate('D, d M Y H:i:s +0000', $time->getTimestamp()) . "\r\nMIME-Version: 1.0\r\n" . ($case['headers'] !== '' ? $case['headers'] . "\r\n" : '')
				. "Content-Type: text/plain; charset=utf-8\r\n\r\n" . $case['text'] . "\r\n";
			$this->ids[$key] = (int)$import->import($this->client, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => ++$uid, 'arrival' => true, 'seen' => false])['id'];
		}
		$checked = $answers ? $this->answer($cases) : 0;
		foreach ($cases as $key => $case) if ($case['decision'] === 'wait') $this->wait($this->ids[$key]);
		return ['tenant' => $this->client, 'cases' => count($cases), 'messages' => count(array_unique($this->ids)), 'checked' => $checked, 'answers' => count(array_filter(array_column($cases, 'hint')))];
	}

	/**
	 * What the inbox shows for each case beside what it should show, and the measures of docs/mail-quality.md. Reads only.
	 * @return array{cases: array<string, array>, first: list<string>, summary: array}
	 */
	public function evaluate(DateTimeImmutable $now): array
	{
		$this->actor();
		$zone = Mail_Service_Deadline::zone($this->db, $this->client);
		$cases = MailQualityCorpus::all($now, $zone);
		$keys = array_flip($this->ids);
		$inbox = new Mail_Model_Inbox();
		$all = static function (string $view) use ($inbox, $zone): array {
			$rows = [];
			for ($page = 1; ; $page++) {
				$list = $inbox->messages(null, $page, Mail_Model_Inbox::filter(['view' => $view]), $zone);
				foreach ($list['rows'] as $row) $rows[(int)$row['id']] = $row + ['place' => count($rows) + 1];
				if ($page >= $list['pages']) return $rows;
			}
		};
		$open = $all('open');
		$tidy = $all('tidy');
		$first = array_map(static fn(array $row) => $keys[(int)$row['id']] ?? '?', $inbox->first(null, null, [], $zone));
		$hints = array_column($this->db->fetchAll('SELECT mailmessageid, state, priority, deadline, duedate FROM mailai WHERE clientid = ?', [$this->client]), null, 'mailmessageid');
		$result = [];
		foreach ($cases as $key => $case) {
			$id = $this->ids[$key];
			$row = $open[$id] ?? null;
			$hint = ($hints[$id]['state'] ?? '') === 'done' ? $hints[$id] : null;
			$shown = self::shown($row, $hint, $tidy[$id] ?? null);
			$miss = self::miss($shown, $case['expect']);
			// The sign of a failure without AI (Mail_Model_Inbox::outage()), where the row carries it; no expected field.
			$result[$key] = ['rule' => $case['rule'], 'lang' => $case['lang'], 'box' => $case['box'], 'hint' => $case['hint'] !== null, 'stored' => $hint !== null, 'expect' => $case['expect'],
				'shown' => $shown, 'ai day' => $hint['duedate'] ?? null, 'sign' => (int)($row['opensign'] ?? 0) === 1, 'place' => $row['place'] ?? null, 'miss' => $miss];
		}
		return ['cases' => $result, 'first' => $first, 'summary' => self::summary($result, $open, $keys)];
	}

	/**
	 * What the inbox shows for one message: its row of the open view ($row, null when not open), its AI result when done
	 * ($hint) and its row of the tidy view ($tidy, null when not there).
	 * @return array{group: string, first: bool, urgent: bool, deadline: string, tidy: string}
	 */
	public static function shown(?array $row, ?array $hint, ?array $tidy): array
	{
		$rank = (int)($row['openrank'] ?? 0);
		// An open row shows its own day (deadline()): none when people set or removed it, when the AI's one expired or a
		// later message took its place; its words only as the row shows them. Without a row the AI's day stands in.
		$day = $row !== null ? $row['duedate'] : $hint['duedate'] ?? null;
		$words = trim((string)($hint['deadline'] ?? '')) !== '' && ($row === null || !(int)$row['deadlineset'] && !(int)$row['aiexpired']);
		return ['group' => self::RANKS[$rank] ?? 'none', 'first' => $rank >= 1 && $rank <= 3,
			'urgent' => ($hint['priority'] ?? '') === 'dringend' && (int)($row['aiexpired'] ?? 0) === 0,
			'deadline' => $day !== null ? (string)$day : ($words ? 'words' : 'none'),
			'tidy' => $tidy !== null ? (string)($tidy['tidykind'] ?? 'none') . ($tidy['tidydoubt'] !== null ? ' (doubt)' : '') : 'none'];
	}

	/** The fields of what is shown that differ from what is expected. @return list<string> */
	public static function miss(array $shown, array $expect): array
	{
		return array_keys(array_filter(array_map(static fn(string $field) => $shown[$field] !== $expect[$field], array_combine(['group', 'first', 'urgent', 'deadline', 'tidy'], ['group', 'first', 'urgent', 'deadline', 'tidy']))));
	}

	/** The measures: hits per field, confusions per group, order, the urgent ones without a hint and the counter-cases. */
	public static function summary(array $result, array $open, array $keys): array
	{
		$part = static fn(bool $hint) => array_filter($result, static fn(array $case) => $case['hint'] === $hint);
		$hits = static function (array $cases): array {
			$fields = ['group' => 0, 'first' => 0, 'urgent' => 0, 'deadline' => 0, 'tidy' => 0];
			foreach ($cases as $case) foreach ($fields as $field => $count) $fields[$field] += in_array($field, $case['miss'], true) ? 0 : 1;
			return ['cases' => count($cases)] + $fields;
		};
		$confusion = [];
		foreach ($result as $case) if ($case['shown']['group'] !== $case['expect']['group']) {
			$pair = $case['expect']['group'] . ' → ' . $case['shown']['group'] . ($case['hint'] ? '' : ' (no hint)');
			$confusion[$pair] = ($confusion[$pair] ?? 0) + 1;
		}
		ksort($confusion);
		// Order: an urgent or due message listed behind an open one that is neither, on the first page and among all, each
		// among the cases with a hint and among those without one (the twins stand beside each other in the list).
		$order = static function (int $limit, bool $hint) use ($result, $open, $keys): array {
			$behind = [];
			$seen = null;
			foreach (array_slice($open, 0, $limit, true) as $id => $row) {
				$case = $result[$keys[$id] ?? ''] ?? null;
				if ($case === null || $case['hint'] !== $hint) continue;
				$high = in_array($case['expect']['group'], ['due', 'urgent'], true) || $case['expect']['urgent'];
				if (!$high && $seen === null) $seen = $keys[$id];
				elseif ($high && $seen !== null) $behind[] = $keys[$id] . ' behind ' . $seen;
			}
			return $behind;
		};
		$counter = array_filter($result, static fn(array $case) => $case['rule'] === 'N') + array_filter($result, static fn(string $key) => (bool)preg_match('/^(norush|invoice|past)-/', $key), ARRAY_FILTER_USE_KEY);
		return ['hits' => ['with hint' => $hits($part(true)), 'without hint' => $hits($part(false))], 'confusion' => $confusion,
			'order' => ['with hint' => ['first page' => $order(Mail_Model_Inbox::PAGE_SIZE, true), 'all' => $order(PHP_INT_MAX, true)],
				'without hint' => ['first page' => $order(Mail_Model_Inbox::PAGE_SIZE, false), 'all' => $order(PHP_INT_MAX, false)]],
			// Two stages of the deadline: the day the AI's words give (ai day) and the one the inbox shows; where they differ,
			// the display dropped or replaced the AI's day (expired, set by people, taken over by a later message) or added one.
			'ai day not shown' => array_map(static fn(array $case) => $case['ai day'] . ' → ' . $case['shown']['deadline'],
				array_filter($result, static fn(array $case) => $case['ai day'] !== null && $case['shown']['deadline'] !== $case['ai day'])),
			'shown without ai day' => array_map(static fn(array $case) => $case['shown']['deadline'],
				array_filter($result, static fn(array $case) => $case['ai day'] === null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $case['shown']['deadline']) === 1)),
			'urgent without hint' => array_map(static fn(array $case) => $case['shown']['group'] . ($case['sign'] ? ' (sign)' : '') . ' @' . ($case['place'] ?? '-'),
				array_filter($result, static fn(array $case) => $case['expect']['urgent'] && !$case['hint'])),
			'counter' => ['false urgent' => array_keys(array_filter($result, static fn(array $case) => $case['shown']['urgent'] && !$case['expect']['urgent'])),
				'false first' => array_keys(array_filter($result, static fn(array $case) => $case['shown']['first'] && !$case['expect']['first'])),
				'fall out' => array_keys(array_filter($result, static fn(array $case) => $case['shown']['group'] === 'none' && $case['expect']['group'] !== 'none')),
				'false sign' => array_keys(array_filter($result, static fn(array $case) => $case['sign'] && !$case['expect']['urgent'])),
				'counter-cases' => count($counter)]];
	}

	/** The report as text: one line per case with a miss, then the measures. */
	public static function text(array $report): string
	{
		$lines = [];
		foreach ($report['cases'] as $key => $case) {
			if (!$case['miss']) continue;
			$fields = array_map(static fn(string $field) => $field . ' ' . json_encode($case['expect'][$field], JSON_UNESCAPED_UNICODE) . '→' . json_encode($case['shown'][$field], JSON_UNESCAPED_UNICODE), $case['miss']);
			$lines[] = sprintf('MISS %-22s %s %s %s', $key, $case['rule'], $case['stored'] ? 'ai' : '--', implode('; ', $fields));
		}
		$lines[] = 'FIRST ' . implode(', ', $report['first']);
		foreach ($report['summary'] as $name => $value) $lines[] = strtoupper($name) . ' ' . json_encode($value, JSON_UNESCAPED_UNICODE);
		return implode("\n", $lines) . "\n";
	}

	private function mailbox(string $key, string $type, string $stamp): int
	{
		$this->db->insert('mailbox', ['clientid' => $this->client, 'name' => 'Qualität ' . $key . ' (künstlich)', 'address' => $key . '@' . MailQualityCorpus::DOMAIN, 'type' => $type,
			'owneruserid' => $type === 'personal' ? $this->user : null, 'aimode' => 'manual', 'syncenabled' => 0, 'created' => $stamp]);
		$id = (int)$this->db->lastInsertId();
		$this->db->insert('mailboxuser', ['clientid' => $this->client, 'mailboxid' => $id, 'userid' => $this->user, 'canwork' => $type === 'shared' ? 1 : 0, 'created' => $stamp]);
		foreach (['INBOX' => 'inbox', 'Sent' => 'sent'] as $folder => $role) $this->db->insert('mailfolder', ['clientid' => $this->client, 'mailboxid' => $id, 'name' => $folder, 'role' => $role,
			'pathdelimiter' => '/', 'uidvalidity' => 1, 'uidnext' => 1, 'servercount' => 0, 'pendingcount' => 0, 'syncstatus' => 'ok', 'created' => $stamp]);
		return $id;
	}

	// Each case with an answer checked as "Jetzt prüfen" would, the stand-in answering with the case's hint.
	private function answer(array $cases): int
	{
		$worker = new Mail_Service_AiWorker($this->db);
		$inbox = new Mail_Model_Inbox();
		$client = $this->client;
		$done = 0;
		foreach ($cases as $key => $case) {
			if ($case['hint'] === null) continue;
			$inbox->analyse($this->ids[$key], false);
			$provider = new class($case['hint']) implements DEEC_Ai_Provider {
				public function __construct(private array $answer) {}
				public function structured(string $instruction, string $content, array $schema, int $maxTokens): array { return ['status' => 'ok', 'data' => $this->answer, 'usage' => ['input' => 0, 'output' => 0]]; }
				public function model(): string { return Mail_Service_Ai::MODEL; }
			};
			$done += $worker->now($client, $this->user, $this->ids[$key], static fn(int $tenant, array $access): ?DEEC_Ai_Provider => $tenant === $client ? $provider : null) === 'done' ? 1 : 0;
		}
		return $done;
	}

	// People decided to wait for the customer.
	private function wait(int $id): void
	{
		$message = (new Mail_Model_Inbox())->message($id);
		$follow = new Mail_Service_Follow(Mail_Service_Deadline::zone($this->db, $this->client), $this->db);
		$follow->change($message, 'need', 'waiting', (int)($follow->state($message)['matter']['revision'] ?? 0), 'customer');
	}

	// The tenant's administrator as the signed-in user of this process.
	private function actor(): void
	{
		Zend_Auth::getInstance()->getStorage()->write((object)['id' => $this->user, 'clientid' => $this->client]);
		Zend_Registry::set('User', $this->db->fetchRow('SELECT id, name, clientid, admin, systemoperator, activated, deleted FROM user WHERE id = ?', [$this->user]));
		Zend_Registry::set('Client', ['id' => $this->client, 'parentid' => 0, 'modules' => []]);
		Zend_Registry::set('Config', ['timezone' => Mail_Service_Deadline::zone($this->db, $this->client)->getName()]);
	}
}
