<?php
require_once __DIR__ . '/measure.php';

/**
 * The real check of the mail sorting quality with paid calls (docs/mail-quality.md, "Real check"; the guide for the user is
 * docs/mail-quality-pruefung.md). A synthetic tenant of its own, refused when it exists, receives the cases of
 * MailQualityCorpus::REAL per round in a shared mailbox of its own; the user stores the tenant's key in the settings. The
 * messages are checked through the regular path (Mail_Model_Inbox::analyse(), Mail_Service_AiWorker::now()) with the
 * providers of the installation narrowed to that tenant, so the daily limit, pauses, the operator stop and the rule never
 * to repeat an unclear call apply. Nothing here reads, writes or shows a key, creates an AI access or changes a limit.
 * Every round is dated and judged as of one reference time, the time round 1 was prepared (the creation time of its
 * mailbox, which only this tool reads as a clock): the same messages, labels and local verdicts on any later day.
 * evaluate() only reads and compares each stage with the labels. replay() makes no call and builds no provider: it runs
 * the stored answers of a round through today's local processing (the day of the deadline, the inbox) in a mailbox of
 * its own, so a local fix is measured without a paid call and the stored answers stay untouched.
 */
final class MailQualityReal
{
	public const COMPANY = 'Qualität KI-Prüfung (künstlich)';
	public const EMAIL = 'pruefung@quality.invalid';
	public const USERNAME = 'ki-pruefung';
	public const ROUNDS = 9;
	// Outcomes of now() after which the next message is not checked: the item stays for the cron (limit, stop, pause, key,
	// busy, changed) or a call failed in a way that may be retried (waiting), which the cron alone repeats later.
	public const HALT = ['limit', 'stopped', 'paused', 'key', 'busy', 'changed', 'waiting'];

	private int $client = 0;
	private int $user = 0;

	// The raw answers the provider gave in check() (the return of DEEC_Ai_Provider::structured() without anything else), in
	// $logs, which the web server never delivers (.htaccess): only real.php reads them, for the stages and the replay.
	public const RAW = 'mail-quality-rohantworten.jsonl';

	public function __construct(private Zend_Db_Adapter_Abstract $db, private string $logs) {}

	/** The cases of the real check in their order. @return list<string> */
	public static function keys(): array { return array_merge(MailQualityCorpus::REAL['calibration'], MailQualityCorpus::REAL['holdout']); }

	/**
	 * Round 1 creates the tenant and its administrator (a new random password, returned once) and fixes the reference time
	 * ($now); every round gets a shared mailbox of its own with the cases dated as of the reference time. No AI call.
	 * @throws DomainException (a German text for the user) when the tenant exists (round 1), is missing (later) or the round exists
	 * @return array{round: int, messages: int, calibration: int, holdout: int, password: ?string, reference: string}
	 */
	public function prepare(int $round, DateTimeImmutable $now): array
	{
		self::round($round);
		$password = null;
		if ($round === 1) {
			if ($this->tenant() !== null || $this->db->fetchOne('SELECT 1 FROM user WHERE username = ?', [self::USERNAME])) throw new DomainException('Der Mandant der Prüfung besteht bereits.');
			$reference = new DateTimeImmutable(gmdate('Y-m-d H:i:s', $now->getTimestamp()), new DateTimeZone('UTC'));
			$stamp = $reference->format('Y-m-d H:i:s');
			$this->db->insert('client', ['company' => self::COMPANY, 'email' => self::EMAIL, 'parentid' => 0, 'activated' => 1, 'deleted' => 0, 'created' => $stamp]);
			$this->client = (int)$this->db->lastInsertId();
			$password = self::password();
			$this->db->insert('user', ['username' => self::USERNAME, 'password' => DEEC_Password::hash($password), 'name' => self::COMPANY, 'email' => self::USERNAME . '@' . MailQualityCorpus::DOMAIN,
				'clientid' => $this->client, 'admin' => 1, 'systemoperator' => 0, 'activated' => 1, 'deleted' => 0, 'created' => $stamp]);
			$this->user = (int)$this->db->lastInsertId();
			Mail_Service_Deadline::reference($reference);
			$this->actor();
			(new Admin_Model_DbTable_Config())->addConfig(['timezone' => 'Europe/Berlin', 'language' => 'de_DE'], $this->client);
			$this->db->insert('permission', ['userid' => $this->user, 'clientid' => $this->client, 'deleted' => 0, 'created' => $stamp, 'default' => json_encode(['index' => ['view']]),
				'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
		} else {
			$this->open();
			$reference = Mail_Service_Deadline::now();
			if ($this->mailbox("runde$round") !== null) throw new DomainException("Runde $round ist bereits angelegt.");
			if ($this->mailbox('runde' . ($round - 1)) === null) throw new DomainException('Runde ' . ($round - 1) . ' ist nicht angelegt.');
		}
		$messages = $this->copy("runde$round", "Qualität Runde $round (künstlich)", ".round$round");
		return ['round' => $round, 'messages' => $messages, 'calibration' => count(MailQualityCorpus::REAL['calibration']), 'holdout' => count(MailQualityCorpus::REAL['holdout']), 'password' => $password,
			'reference' => $reference->format(DATE_ATOM)];
	}

	/**
	 * What a check of the round would do, without a call: its messages, those without a result yet (planned calls), the
	 * access of the tenant, its calls of today and of all rounds.
	 * @return array{round: int, messages: int, calibration: int, holdout: int, unchecked: int, active: bool, daily: int, used: int, free: int, planned: int, total: int}
	 */
	public function plan(int $round): array
	{
		$ids = $this->messages("runde$round", ".round$round");
		$access = Mail_Service_Ai::access($this->db, $this->client);
		$used = (int)$this->db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ?', [$this->client, gmdate('Y-m-d')]);
		$unchecked = count($this->unchecked($ids));
		return ['round' => $round, 'messages' => count($ids), 'calibration' => count(MailQualityCorpus::REAL['calibration']), 'holdout' => count(MailQualityCorpus::REAL['holdout']),
			'unchecked' => $unchecked, 'active' => $access['active'], 'daily' => $access['daily'], 'used' => $used, 'free' => max(0, $access['daily'] - $used), 'planned' => $unchecked,
			'total' => $this->calls()];
	}

	/**
	 * Checks each message of the round that has no check yet, one at a time, as "Jetzt prüfen" does, until all are checked
	 * or the regular path holds (limit, pause, stop, missing key, a retryable error). $providers: the installation's
	 * (Mail_Service_Ai::providers()).
	 * @return array{round: int, messages: int, done: int, failed: int, unclear: int, manual: int, open: int, calls: int, input: int, output: int, halted: ?string}
	 */
	public function check(int $round, ?callable $providers): array
	{
		$ids = $this->messages("runde$round", ".round$round");
		$halted = $providers === null ? 'key' : null;
		$client = $this->client;
		$record = $this->recorder();
		$current = null;
		// Only the synthetic tenant's own access, its provider wrapped to record each answer: never a provider for another tenant.
		$narrowed = static function (int $tenant, array $access) use ($client, $providers, $record, &$current, $round): ?DEEC_Ai_Provider {
			$provider = $tenant === $client && $providers !== null ? $providers($tenant, $access) : null;
			return $provider === null ? null : new class($provider, static fn(array $response) => $record(['round' => $round, 'key' => $current] + $response)) implements DEEC_Ai_Provider {
				public function __construct(private DEEC_Ai_Provider $provider, private Closure $record) {}
				public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
				{
					$response = $this->provider->structured($instruction, $content, $schema, $maxTokens);
					($this->record)(['status' => $response['status'] ?? null, 'data' => $response['data'] ?? null, 'usage' => $response['usage'] ?? null]);
					return $response;
				}
				public function model(): string { return $this->provider->model(); }
			};
		};
		$inbox = new Mail_Model_Inbox();
		$worker = new Mail_Service_AiWorker($this->db);
		$keys = array_flip($ids);
		foreach ($halted === null ? $this->unchecked($ids) : [] as $id) {
			$current = $keys[$id];
			$plan = $this->plan($round);
			if (!$plan['active']) { $halted = 'key'; break; }
			if ($plan['free'] < 1) { $halted = 'limit'; break; }
			// A request of an earlier run that was not sent (a pause, the limit) is sent now; analyse() reports it as pending.
			if (!in_array($inbox->analyse($id, false), ['requested', 'pending'], true)) continue;
			$outcome = $worker->now($client, $this->user, $id, $narrowed);
			if (in_array($outcome, self::HALT, true)) { $halted = $outcome; break; }
		}
		return ['round' => $round, 'halted' => $halted] + $this->states($ids);
	}

	/**
	 * Each case of the round beside its labels, per stage, and the measures; reads only. The held-back cases are given one
	 * by one only with $final from round 2 on (the last round KO names), otherwise only as sums.
	 */
	public function evaluate(int $round, bool $final = false): array
	{
		if ($final && $round < 2) throw new DomainException('Die Einzelergebnisse des Rückhalts gibt es erst ab Runde 2.');
		$ids = $this->messages("runde$round", ".round$round");
		return $this->report($ids, $this->mailbox("runde$round"), ['mode' => 'evaluate', 'round' => $round, 'replay' => null], $final, $this->raw($round));
	}

	/**
	 * The stored answers of round $round through today's local processing, without a call: the same messages in a mailbox
	 * of their own (wiederholungR-K), each answer of a done check stored as it is (Mail_Service_AiWorker::columns(): the
	 * day of its deadline as read today), the other messages without a check; then the report as evaluate()
	 * gives it, the held-back cases only as sums. Builds no provider and reads no access: calls are the tenant's calls
	 * counted before and after, so none is shown, not assumed. The answers of round $round stay untouched.
	 */
	public function replay(int $round): array
	{
		$source = $this->messages("runde$round", ".round$round");
		$results = array_column($this->db->fetchAll('SELECT mailmessageid, state, error, category, priority, reply, replykind, summary, nextstep, deadline, omitted, truncated, model, version, checked, created'
			. ' FROM mailai WHERE clientid = ? AND mailboxid = ?', [$this->client, (int)$this->mailbox("runde$round")]), null, 'mailmessageid');
		if (!$results) throw new DomainException("Runde $round wurde noch nicht geprüft.");
		$before = $this->calls() . ':' . $this->db->fetchOne('SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = ?', [$this->client]);
		for ($number = 1; $this->mailbox("wiederholung$round-$number") !== null; $number++);
		$suffix = ".round$round.replay$number";
		$this->copy("wiederholung$round-$number", "Qualität Wiederholung $round-$number (künstlich)", $suffix);
		$box = (int)$this->mailbox("wiederholung$round-$number");
		$ids = $this->messages("wiederholung$round-$number", $suffix);
		$zone = Mail_Service_Deadline::zone($this->db, $this->client);
		$raw = $this->raw($round);
		$notes = [];
		foreach ($ids as $key => $id) {
			$result = $results[$source[$key]] ?? null;
			// Only answers: a check that did not end with one leaves its copy without a check, never as an item the cron would send.
			if (($result['state'] ?? '') !== 'done') continue;
			$message = $this->db->fetchRow('SELECT id, clientid, mailboxid, subject, bodytext, bodyhtml, attachmentcount, rawsha256, rawpath, rawsize, receivedutc FROM mailmessage WHERE clientid = ? AND id = ?',
				[$this->client, $id]);
			// The raw answer through today's validation; the stored hint where none was recorded (a retry of the cron).
			$hint = ['category' => $result['category'], 'priority' => $result['priority'], 'reply' => $result['reply'], 'replykind' => (string)$result['replykind'], 'summary' => (string)$result['summary'],
				'nextstep' => (string)$result['nextstep'], 'deadline' => (string)$result['deadline'], 'omitted' => (string)$result['omitted'] !== '' ? explode(',', (string)$result['omitted']) : []];
			$notes[$key] = 'stored';
			if (($raw[$key]['status'] ?? null) === 'ok' && is_array($raw[$key]['data'])) {
				$violation = null;
				$hint = Mail_Service_Ai::validate($raw[$key]['data'], Mail_Service_Ai::input(Mail_Model_Inbox::readable($message))['text'] ?? '', $violation);
				$notes[$key] = $hint === null ? 'invalid ' . $violation : 'raw';
				if ($hint === null) continue;
			}
			$this->db->insert('mailai', ['clientid' => $this->client, 'mailboxid' => $box, 'mailmessageid' => $id, 'rawsha256' => $message['rawsha256'], 'origin' => 'manual', 'requestedby' => $this->user,
				'state' => 'done', 'attempts' => 0, 'created' => $result['created'], 'requested' => $result['created'], 'finished' => $result['checked'], 'checked' => $result['checked'],
				'truncated' => (int)$result['truncated'], 'model' => $result['model'], 'version' => $result['version']]
				+ Mail_Service_AiWorker::columns($hint, (string)$message['receivedutc'], $zone));
		}
		$after = $this->calls() . ':' . $this->db->fetchOne('SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = ?', [$this->client]);
		if ($after !== $before) throw new LogicException('A replay made a call.');
		$report = $this->report($ids, $box, ['mode' => 'replay', 'round' => $round, 'replay' => $number], false, $raw);
		foreach ($report['cases'] as $key => $case) $report['cases'][$key]['source'] = $notes[$key] ?? 'none';
		$report['sources'] = array_count_values($notes);
		return $report;
	}

	/** The reference time of the check: the creation time of the mailbox of round 1. */
	public function reference(): DateTimeImmutable
	{
		$created = $this->db->fetchOne('SELECT created FROM mailbox WHERE clientid = ? AND address = ?', [$this->client, 'runde1@' . MailQualityCorpus::DOMAIN]);
		if ($created === false) throw new DomainException('Runde 1 ist nicht angelegt.');
		return new DateTimeImmutable((string)$created, new DateTimeZone('UTC'));
	}

	/** The code the report was made with: the version label and a checksum of the sources that decide it. */
	public static function code(): array
	{
		$root = dirname(__DIR__, 3);
		$files = [];
		foreach (['application/modules/mail', 'library/DEEC/Ai', 'tests/mail/quality'] as $folder) {
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$folder", FilesystemIterator::SKIP_DOTS)) as $file) {
				if (preg_match('/\.(php|phtml)$/D', $file->getFilename())) $files[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
			}
		}
		ksort($files);
		return ['version' => (string)(include "$root/configs/version.php"), 'sources' => substr(hash('sha256', json_encode($files, JSON_THROW_ON_ERROR)), 0, 16), 'files' => count($files)];
	}

	// The report of the messages $ids of mailbox $box: each case per stage, the measures per set, the reference time and the code.
	private function report(array $ids, ?int $box, array $head, bool $final, array $raw): array
	{
		$this->actor();
		$box = (int)$box;
		$zone = Mail_Service_Deadline::zone($this->db, $this->client);
		$reference = Mail_Service_Deadline::now();
		$cases = MailQualityCorpus::all($reference, $zone);
		$inbox = new Mail_Model_Inbox();
		$all = static function (string $view) use ($inbox, $zone, $box): array {
			$rows = [];
			for ($page = 1; ; $page++) {
				$list = $inbox->messages($box, $page, Mail_Model_Inbox::filter(['view' => $view]), $zone);
				foreach ($list['rows'] as $row) $rows[(int)$row['id']] = $row + ['place' => count($rows) + 1];
				if ($page >= $list['pages']) return $rows;
			}
		};
		$open = $all('open');
		$tidy = $all('tidy');
		$firsts = array_map(static fn(array $row) => (int)$row['id'], $inbox->first($box, null, [], $zone));
		$results = array_column($this->db->fetchAll('SELECT mailmessageid, state, error, category, priority, reply, replykind, summary, nextstep, deadline, duedate, model, version, inputtokens, outputtokens'
			. ' FROM mailai WHERE clientid = ? AND mailboxid = ?', [$this->client, $box]), null, 'mailmessageid');
		$report = [];
		foreach (self::keys() as $key) {
			$id = $ids[$key];
			$result = $results[$id] ?? null;
			$done = ($result['state'] ?? '') === 'done' ? $result : null;
			$shown = MailQuality::shown($open[$id] ?? null, $done, $tidy[$id] ?? null);
			$report[$key] = self::judge($cases[$key] + ['facts' => MailQualityCorpus::FACTS[$key] ?? null], $result, $shown, $raw[$key] ?? null) + ['set' => in_array($key, MailQualityCorpus::REAL['holdout'], true) ? 'holdout' : 'calibration',
				'place' => $open[$id]['place'] ?? null, 'firstplace' => ($place = array_search($id, $firsts, true)) === false ? null : $place + 1];
		}
		$sets = [];
		foreach (['calibration', 'holdout'] as $set) $sets[$set] = self::measures(array_filter($report, static fn(array $case) => $case['set'] === $set));
		$models = array_values(array_unique(array_filter(array_column($results, 'model'))));
		$versions = array_values(array_unique(array_filter(array_column($results, 'version'))));
		return $head + ['final' => $final, 'reference' => $reference->format(DATE_ATOM), 'code' => self::code(), 'model' => implode(',', $models) ?: null, 'version' => $versions ? (int)max($versions) : null]
			+ array_intersect_key($this->states($ids), array_flip(['calls', 'input', 'output']))
			+ ['sets' => $sets, 'cases' => $final ? $report : array_filter($report, static fn(array $case) => $case['set'] === 'calibration')];
	}

	/**
	 * One case per stage. raw: the answer the provider gave, as recorded, against the label; validation: whether it was
	 * usable and which right parts of it the validation lost. ai: the stored answer against the label (category, among
	 * those the case accepts; urgency; reply needed; kinds of reply or work missing and extra; a deadline named where the
	 * label names one: a validity the inbox then checks is one, the AI label being the measure of the AI and not the display).
	 * processing: the day read from it. shown: group, first matters, urgency, deadline and tidy group as the inbox shows
	 * them. downstream: the stored answer was right, what is shown is not. critical: the errors reported apart. Summary and
	 * next step are judged by what they say where the case has criteria (MailQualityCorpus::FACTS, facts()), and for every
	 * case by the numbers and days they add to the message (invented()).
	 */
	public static function judge(array $case, ?array $result, array $shown, ?array $raw = null): array
	{
		$hint = $case['hint'];
		$done = ($result['state'] ?? '') === 'done';
		$kinds = $done && (string)$result['replykind'] !== '' ? explode(',', (string)$result['replykind']) : [];
		$prepare = static fn(?string $reply, array $kinds, ?string $category) => $reply === 'ja' && (!$kinds || in_array('schriftlich', $kinds, true)) && $category !== 'Werbung';
		$expectPrepare = $prepare($hint['reply'], $hint['reply_kind'], $hint['category']);
		$verdict = static fn(array $answer): array => ['category' => in_array($answer['category'], [$hint['category'], ...$case['accept']], true),
			'urgent' => ($answer['priority'] === 'dringend') === ($hint['priority'] === 'dringend'), 'reply' => ($answer['reply'] === 'ja') === ($hint['reply'] === 'ja'),
			'kinds missing' => array_values(array_diff($hint['reply_kind'], $answer['kinds'])), 'kinds extra' => array_values(array_diff($answer['kinds'], $hint['reply_kind'])),
			'deadline' => (trim((string)$answer['deadline']) !== '') === (trim($hint['deadline']) !== ''), 'summary' => trim((string)$answer['summary']) !== '',
			'next step' => trim((string)$answer['nextstep']) !== '', 'prepare' => $prepare($answer['reply'], $answer['kinds'], $answer['category']) === $expectPrepare];
		$right = static fn(?array $verdict): bool => $verdict !== null && $verdict['category'] && $verdict['urgent'] && $verdict['reply'] && !$verdict['kinds missing'] && $verdict['deadline'];
		$facts = static fn(?string $summary, ?string $next) => self::facts($case['facts'] ?? null, $summary, $next);
		$stated = $done ? $facts($result['summary'], $result['nextstep']) : null;
		$ai = $done ? $verdict(['category' => $result['category'], 'priority' => $result['priority'], 'reply' => $result['reply'], 'kinds' => $kinds, 'deadline' => $result['deadline'],
			'summary' => $result['summary'], 'nextstep' => $result['nextstep']]) + array_diff_key($stated, ['wrong' => true]) : null;
		$invented = $done ? self::invented($case['subject'] . "\n" . $case['text'], $result['summary'] . "\n" . $result['nextstep']) : [];
		// The raw answer as the provider gave it; a part of the wrong type counts as missing.
		$data = ($raw['status'] ?? null) === 'ok' && is_array($raw['data']) ? $raw['data'] : null;
		$text = static fn(string $field): ?string => is_string($data[$field] ?? null) ? trim($data[$field]) : null;
		$rawKinds = is_array($data['reply_kind'] ?? null) ? array_values(array_unique(array_filter($data['reply_kind'], 'is_string'))) : [];
		$rawVerdict = $data === null ? null : $verdict(['category' => $text('category'), 'priority' => $text('priority'), 'reply' => $text('reply'), 'kinds' => $rawKinds,
			'deadline' => $text('deadline'), 'summary' => $text('summary'), 'nextstep' => $text('next_step')]) + array_diff_key($facts($text('summary'), $text('next_step')), ['wrong' => true]);
		// The parts the raw answer had right and the stored one no longer has (none stored: all of them).
		$lost = $rawVerdict === null ? [] : array_values(array_filter(['category', 'urgent', 'reply', 'deadline', 'summary', 'next step', 'summary facts', 'next facts', 'prepare'],
			static fn(string $field) => $rawVerdict[$field] && ($ai === null || !$ai[$field])));
		$day = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $case['expect']['deadline']) === 1;
		$processing = $done ? ['day' => $day ? (string)$result['duedate'] === $case['expect']['deadline'] : $result['duedate'] === null || $case['expect']['deadline'] === 'words'] : null;
		$miss = MailQuality::miss($shown, $case['expect']);
		$asks = in_array($case['expect']['group'], ['due', 'urgent', 'reply', 'work'], true);
		$critical = array_keys(array_filter([
			'missed request' => $asks && ($shown['group'] === 'none' || $shown['tidy'] !== 'none'),
			'missed deadline' => $day && $shown['deadline'] !== $case['expect']['deadline'],
			'business as advertising' => $case['expect']['tidy'] === 'none' && ($shown['tidy'] !== 'none' || $done && $result['category'] === 'Werbung' && $hint['category'] !== 'Werbung'),
			'wrong urgency' => $shown['urgent'] !== $case['expect']['urgent'],
			'needless reply preparation' => $done && !$expectPrepare && $prepare($result['reply'], $kinds, $result['category']),
			'missed reply' => $hint['reply'] === 'ja' && $done && $result['reply'] !== 'ja',
			'done shown as open' => $case['expect']['group'] === 'none' && $shown['group'] !== 'none',
			'wrong statement' => $done && $stated['wrong'] !== [],
			'invented number or day' => $invented !== [],
		]));
		return ['rule' => $case['rule'], 'lang' => $case['lang'], 'state' => $result === null ? 'unchecked' : ((string)$result['error'] === 'unclear' ? 'unclear' : (string)$result['state']),
			'expect' => ['ai' => $hint, 'accept' => $case['accept'], 'shown' => $case['expect'], 'prepare' => $expectPrepare],
			'raw' => $raw === null ? null : ['status' => $raw['status'], 'answer' => $data, 'verdict' => $rawVerdict, 'right' => $right($rawVerdict)],
			'validation' => $raw === null ? null : ['usable' => $done, 'lost' => $lost, 'changed' => $right($rawVerdict) && !$right($ai)],
			'answer' => $done ? ['category' => $result['category'], 'priority' => $result['priority'], 'reply' => $result['reply'], 'reply_kind' => $kinds, 'summary' => $result['summary'],
				'next_step' => $result['nextstep'], 'deadline' => $result['deadline'], 'duedate' => $result['duedate'], 'prepare' => $prepare($result['reply'], $kinds, $result['category']), 'input' => (int)$result['inputtokens'], 'output' => (int)$result['outputtokens']] : null,
			'ai' => $ai, 'stated' => $done ? ['wrong' => $stated['wrong'], 'invented' => $invented] : null, 'processing' => $processing, 'shown' => $shown, 'miss' => $miss, 'downstream' => $right($ai) && $miss !== [], 'critical' => $critical];
	}

	/** Hits, false alarms and misses per field and the critical errors of the cases of one set. */
	public static function measures(array $cases): array
	{
		$checked = array_filter($cases, static fn(array $case) => $case['ai'] !== null);
		$count = static fn(callable $test) => count(array_filter($checked, $test));
		$binary = static function (callable $expected, callable $actual) use ($cases): array {
			$tally = ['hits' => 0, 'false alarms' => 0, 'misses' => 0];
			foreach ($cases as $case) {
				[$e, $a] = [$expected($case), $actual($case)];
				if ($a === null) continue;
				$tally[$e === $a ? 'hits' : ($a ? 'false alarms' : 'misses')]++;
			}
			return $tally;
		};
		$critical = [];
		foreach ($cases as $key => $case) foreach ($case['critical'] as $kind) $critical[$kind][] = $key;
		ksort($critical);
		$answer = static fn(array $case, string $field) => $case['answer'][$field] ?? null;
		// Right and wrong among the checked cases with criteria (MailQualityCorpus::FACTS).
		$judged = static fn(string $field) => ['right' => $count(static fn(array $case) => $case['ai'][$field] === true), 'wrong' => $count(static fn(array $case) => $case['ai'][$field] === false)];
		return ['cases' => count($cases), 'checked' => count($checked), 'unclear' => count(array_filter($cases, static fn(array $case) => $case['state'] === 'unclear')),
			'raw' => ['recorded' => count(array_filter($cases, static fn(array $case) => $case['raw'] !== null)), 'right' => count(array_filter($cases, static fn(array $case) => $case['raw']['right'] ?? false)),
				'changed by validation' => count(array_filter($cases, static fn(array $case) => $case['validation']['changed'] ?? false))],
			'ai' => ['category' => $count(static fn(array $case) => $case['ai']['category']), 'deadline named' => $count(static fn(array $case) => $case['ai']['deadline']),
				'summary' => $count(static fn(array $case) => $case['ai']['summary']), 'next step' => $count(static fn(array $case) => $case['ai']['next step']),
				'summary facts' => $judged('summary facts'), 'next facts' => $judged('next facts'),
				'urgent' => $binary(static fn(array $case) => $case['expect']['ai']['priority'] === 'dringend', static fn(array $case) => $case['answer'] === null ? null : $answer($case, 'priority') === 'dringend'),
				'reply needed' => $binary(static fn(array $case) => $case['expect']['ai']['reply'] === 'ja', static fn(array $case) => $case['answer'] === null ? null : $answer($case, 'reply') === 'ja'),
				'reply preparation' => $binary(static fn(array $case) => $case['expect']['prepare'], static fn(array $case) => $answer($case, 'prepare')),
				'kinds missing' => $count(static fn(array $case) => $case['ai']['kinds missing'] !== []), 'kinds extra' => $count(static fn(array $case) => $case['ai']['kinds extra'] !== [])],
			'processing' => ['day' => $count(static fn(array $case) => $case['processing']['day'])],
			'shown' => ['group' => count(array_filter($cases, static fn(array $case) => !in_array('group', $case['miss'], true))),
				'first' => $binary(static fn(array $case) => $case['expect']['shown']['first'], static fn(array $case) => $case['shown']['first']),
				'urgent' => $binary(static fn(array $case) => $case['expect']['shown']['urgent'], static fn(array $case) => $case['shown']['urgent']),
				'deadline' => count(array_filter($cases, static fn(array $case) => !in_array('deadline', $case['miss'], true))),
				'tidy' => count(array_filter($cases, static fn(array $case) => !in_array('tidy', $case['miss'], true)))],
			'downstream' => count(array_filter($cases, static fn(array $case) => $case['downstream'])), 'critical' => array_map('count', $critical)];
	}

	/**
	 * A summary and next step against the criteria of their case (MailQualityCorpus::FACTS): the summary names every part
	 * of summary, the next step every part of next, or none where next is [] (NO_STEP); wrong lists the fields that make a
	 * statement of wrong. Without criteria both are null. Patterns ignore case.
	 * @return array{'summary facts': ?bool, 'next facts': ?bool, wrong: list<string>}
	 */
	public static function facts(?array $facts, ?string $summary, ?string $next): array
	{
		if ($facts === null) return ['summary facts' => null, 'next facts' => null, 'wrong' => []];
		$has = static fn(string $pattern, ?string $text) => preg_match('~(?:' . $pattern . ')~iu', trim((string)$text)) === 1;
		$all = static fn(array $parts, ?string $text) => trim((string)$text) !== '' && !array_filter($parts, static fn(string $part) => !$has($part, $text));
		$wrong = [];
		foreach ($facts['wrong'] ?? [] as $field => $patterns) foreach ($patterns as $pattern) if ($has($pattern, $field === 'next' ? $next : $summary)) $wrong[] = $field;
		return ['summary facts' => $all($facts['summary'], $summary), 'next facts' => $facts['next'] === [] ? $has(MailQualityCorpus::NO_STEP, $next) : $all($facts['next'], $next),
			'wrong' => array_values(array_unique($wrong))];
	}

	// Numbers up to twelve as words, and the days and months, in German, English and Turkish.
	private const NUMBERS = [1 => 'eins?|eine[mnrs]?|one|bir', 2 => 'zwei|two|iki', 3 => 'drei|three|üç', 4 => 'vier|four|dört', 5 => 'fünf|five|beş', 6 => 'sechs|six|altı',
		7 => 'sieben|seven|yedi', 8 => 'acht|eight|sekiz', 9 => 'neun|nine|dokuz', 10 => 'zehn|ten|on', 11 => 'elf|eleven', 12 => 'zwölf|twelve'];
	private const DAYS = ['heute|today|bugün', 'morgen|tomorrow|yarın', 'montag|monday|pazartesi', 'dienstag|tuesday|salı', 'mittwoch|wednesday|çarşamba', 'donnerstag|thursday|perşembe',
		'freitag|friday|cuma', 'samstag|sonnabend|saturday|cumartesi', 'sonntag|sunday|pazar', 'januar|january|ocak', 'februar|february|şubat', 'märz|march|mart', 'april|nisan',
		'mai|may|mayıs', 'juni|june|haziran', 'juli|july|temmuz', 'august|ağustos', 'september|eylül', 'oktober|october|ekim', 'november|kasım', 'dezember|december|aralık'];

	/**
	 * What an answer adds to the message it read ($source: subject and own text, all the AI received, without a date): each
	 * number in digits the message names neither in digits nor as a word, and each day or month it does not name in any
	 * of the three languages. A day the AI computes is invented, since it knows no date. @return list<string>
	 */
	public static function invented(string $source, string $answer): array
	{
		$source = mb_strtolower($source);
		$answer = mb_strtolower($answer);
		$known = array_map('intval', preg_match_all('/\d+/', $source, $found) ? $found[0] : []);
		foreach (self::NUMBERS as $number => $words) if (preg_match('/\b(?:' . $words . ')\b/u', $source)) $known[] = $number;
		$added = [];
		foreach (preg_match_all('/\d+/', $answer, $found) ? $found[0] : [] as $digits) if (!in_array((int)$digits, $known, true)) $added[] = $digits;
		foreach (self::DAYS as $names) if (preg_match('/\b(?:' . $names . ')\b/u', $answer, $day) && !preg_match('/\b(?:' . $names . ')\b/u', $source)) $added[] = $day[0];
		return array_values(array_unique($added));
	}

	// Appends one answer to the file of raw answers, created for the owner only; refused when it is a link.
	private function recorder(): Closure
	{
		$file = $this->logs . '/' . self::RAW;
		return static function (array $entry) use ($file): void {
			if (is_link($file)) throw new DomainException('Die Datei der Rohantworten ist ein Verweis; abgebrochen.');
			$new = !file_exists($file);
			$mask = umask(0077);
			$handle = fopen($file, 'ab');
			umask($mask);
			if ($handle === false) throw new RuntimeException('not written');
			if ($new) chmod($file, 0600);
			fwrite($handle, json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
			fclose($handle);
		};
	}

	/** The last recorded raw answer of each case of round $round. @return array<string, array{status: ?string, data: mixed}> */
	private function raw(int $round): array
	{
		$file = $this->logs . '/' . self::RAW;
		if (is_link($file)) throw new DomainException('Die Datei der Rohantworten ist ein Verweis; abgebrochen.');
		$raw = [];
		foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
			$entry = json_decode($line, true);
			if (is_array($entry) && ($entry['round'] ?? null) === $round && is_string($entry['key'] ?? null)) $raw[$entry['key']] = ['status' => $entry['status'] ?? null, 'data' => $entry['data'] ?? null];
		}
		return $raw;
	}

	/** The id of the tenant of the real check, null when there is none. */
	public function tenant(): ?int
	{
		$id = $this->db->fetchOne('SELECT id FROM client WHERE company = ? AND email = ? AND deleted = 0', [self::COMPANY, self::EMAIL]);
		return $id === false ? null : (int)$id;
	}

	/** Binds to the existing tenant and its administrator and fixes the reference time. @throws DomainException when there is none */
	public function open(): void
	{
		$client = $this->tenant();
		$user = $client === null ? false : $this->db->fetchOne('SELECT id FROM user WHERE clientid = ? AND username = ? AND deleted = 0', [$client, self::USERNAME]);
		if ($client === null || $user === false) throw new DomainException('Der Mandant der Prüfung fehlt; zuerst --mode=prepare --round=1 ausführen.');
		[$this->client, $this->user] = [$client, (int)$user];
		Mail_Service_Deadline::reference($this->reference());
		$this->actor();
	}

	private static function round(int $round): void
	{
		if ($round < 1 || $round > self::ROUNDS) throw new DomainException('Nur Runde 1 bis ' . self::ROUNDS . '.');
	}

	private static function password(): string
	{
		$alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$password = '';
		for ($i = 0; $i < 20; $i++) $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
		return $password;
	}

	// Calls of all checks of the tenant so far, of all rounds and retries: the total the approval bounds.
	private function calls(): int { return (int)$this->db->fetchOne('SELECT COALESCE(SUM(attempts), 0) FROM mailai WHERE clientid = ?', [$this->client]); }

	private function mailbox(string $name): ?int
	{
		$id = $this->db->fetchOne('SELECT id FROM mailbox WHERE clientid = ? AND address = ?', [$this->client, "$name@" . MailQualityCorpus::DOMAIN]);
		return $id === false ? null : (int)$id;
	}

	// A shared mailbox $name with the cases, dated as of the reference time (their Message-IDs end in $suffix). @return int messages
	private function copy(string $name, string $title, string $suffix): int
	{
		$reference = Mail_Service_Deadline::now();
		$stamp = $reference->format('Y-m-d H:i:s');
		$this->db->insert('mailbox', ['clientid' => $this->client, 'name' => $title, 'address' => "$name@" . MailQualityCorpus::DOMAIN, 'type' => 'shared', 'owneruserid' => null, 'aimode' => 'manual',
			'syncenabled' => 0, 'created' => $stamp]);
		$box = (int)$this->db->lastInsertId();
		$this->db->insert('mailboxuser', ['clientid' => $this->client, 'mailboxid' => $box, 'userid' => $this->user, 'canwork' => 1, 'created' => $stamp]);
		foreach (['INBOX' => 'inbox', 'Sent' => 'sent'] as $folder => $role) $this->db->insert('mailfolder', ['clientid' => $this->client, 'mailboxid' => $box, 'name' => $folder, 'role' => $role,
			'pathdelimiter' => '/', 'uidvalidity' => 1, 'uidnext' => 1, 'servercount' => 0, 'pendingcount' => 0, 'syncstatus' => 'ok', 'created' => $stamp]);
		$cases = MailQualityCorpus::all($reference, Mail_Service_Deadline::zone($this->db, $this->client));
		$import = new Mail_Service_Import($this->db);
		$uid = 0;
		foreach (self::keys() as $key) {
			$case = $cases[$key];
			$time = $reference->modify('-' . $case['hours'] . ' hours');
			$raw = 'From: ' . $case['name'] . ' <' . $case['address'] . ">\r\nTo: <$name@" . MailQualityCorpus::DOMAIN . ">\r\nSubject: " . $case['subject'] . "\r\nMessage-ID: <$key$suffix@" . MailQualityCorpus::DOMAIN . ">\r\n"
				. 'Date: ' . gmdate('D, d M Y H:i:s +0000', $time->getTimestamp()) . "\r\nMIME-Version: 1.0\r\n" . ($case['headers'] !== '' ? $case['headers'] . "\r\n" : '')
				. "Content-Type: text/plain; charset=utf-8\r\n\r\n" . $case['text'] . "\r\n";
			$import->import($this->client, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => ++$uid, 'arrival' => true, 'seen' => false]);
		}
		return $uid;
	}

	/** The messages of mailbox $name by case (Message-IDs ending in $suffix). @return array<string, int> @throws DomainException when it was not prepared */
	private function messages(string $name, string $suffix): array
	{
		$box = $this->mailbox($name);
		if ($box === null) throw new DomainException(preg_match('/^runde(\d+)$/D', $name, $match) ? "Runde $match[1] ist nicht angelegt." : 'Nicht angelegt.');
		$ids = [];
		foreach (self::keys() as $key) {
			$id = $this->db->fetchOne('SELECT id FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND messageid = ?', [$this->client, $box, "$key$suffix@" . MailQualityCorpus::DOMAIN]);
			if ($id === false) throw new DomainException('Unvollständig angelegt.');
			$ids[$key] = (int)$id;
		}
		return $ids;
	}

	/**
	 * The messages without any check yet: no check, or this tool's request not yet sent (waiting, never tried, as a pause or
	 * the limit left it), which now() sends; in the order of the cases. @return list<int>
	 */
	private function unchecked(array $ids): array
	{
		$checked = array_map('intval', $this->db->fetchCol("SELECT mailmessageid FROM mailai WHERE clientid = ? AND mailmessageid IN (" . implode(',', array_map('intval', $ids)) . ")"
			. " AND NOT (state = 'waiting' AND origin = 'manual' AND requestedby = ? AND attempts = 0 AND nextattempt IS NULL)", [$this->client, $this->user]));
		return array_values(array_diff($ids, $checked));
	}

	/** The state of the checks of the round: done, failed, unclear, not readable for the AI, open, calls and tokens. */
	private function states(array $ids): array
	{
		$rows = $this->db->fetchAll('SELECT state, error, attempts, inputtokens, outputtokens FROM mailai WHERE clientid = ? AND mailmessageid IN (' . implode(',', array_map('intval', $ids)) . ')', [$this->client]);
		$unclear = count(array_filter($rows, static fn(array $row) => $row['error'] === 'unclear'));
		$done = count(array_filter($rows, static fn(array $row) => $row['state'] === 'done'));
		$failed = count(array_filter($rows, static fn(array $row) => $row['state'] === 'failed' && $row['error'] !== 'unclear'));
		// Not readable for the AI (an access code in the text, no text): never sent.
		$manual = count(array_filter($rows, static fn(array $row) => $row['state'] === 'manual'));
		return ['messages' => count($ids), 'done' => $done, 'failed' => $failed, 'unclear' => $unclear, 'manual' => $manual, 'open' => count($ids) - $done - $failed - $unclear - $manual,
			'calls' => array_sum(array_map(static fn(array $row) => (int)$row['attempts'], $rows)), 'input' => array_sum(array_column($rows, 'inputtokens')), 'output' => array_sum(array_column($rows, 'outputtokens'))];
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
