<?php

/**
 * Background processing of AI hints (application/cli/mail-ai.php), one message per call. Each item is sent with the
 * own access of its tenant (Mail_Service_Ai::access()), never another tenant's. A work item is reserved in a short transaction (state, generation, the tenant's daily count and the access
 * it is sent with), the call runs without any database lock and its result is taken over only when the item is still
 * the running one of the same generation and the access, the mailbox mode (for a personal mailbox: its owner's release),
 * the message and, for a requested check, the requesting editor or owner still allow it; otherwise the result is dropped. Calls are limited per run and per tenant and UTC
 * day; failed calls count. Tenants take turns: the one with the fewest calls in this run and today goes first. Within
 * a tenant new arrivals and requested checks of one message go first; messages ticked together in the list (origin
 * 'select') and of a check of existing messages (E4.1b, origin 'bulk'), queued or waiting for a retry, follow only while
 * the tenant has room below its share of the daily limit for them (Mail_Service_Ai::bulkDaily()); queued ones are reserved
 * straight from the queue, so they never expire while they wait. A result replaces the item's earlier one (and its time
 * `checked`) only when it is taken over; a repeated check that fails or is dropped leaves the earlier result. Errors
 * that affect every call of an access pause that tenant only; other tenants go on. An answer that may have been processed (unclear) is never repeated automatically.
 */
final class Mail_Service_AiWorker
{
	public const ATTEMPTS = 3;
	private const EXPIRE = 86400;
	private const STALE = 600;
	private const BACKOFF = [120, 600];
	private const PAUSE = ['auth' => 900, 'tls' => 900, 'server' => 300, 'network' => 300, 'timeout' => 300];
	// Errors of one message; any other error pauses the access of the item.
	public const MESSAGE_ERRORS = ['invalid', 'refused', 'request'];
	// Why a check was dropped (discarded, in error): access changed or off, mailbox removed, its mode or release ended, the
	// requester's edit permission ended, the check of existing messages stopped, the message deleted, retrieved anew (other
	// content), moved out of the inbox, deleted on the server or handled. Before 1.2.2 no reason was recorded.
	public const SKIPPED = ['access', 'mailbox', 'mode', 'rights', 'stopped', 'deleted', 'changed', 'moved', 'removed', 'handled'];
	// The reason of a dropped item in SQL, unrecorded before 1.2.2 (it then kept the error of an earlier attempt, if any).
	public static function skipped(string $alias = 'a'): string { return "IF($alias.error IN ('" . implode("', '", self::SKIPPED) . "'), $alias.error, 'unrecorded')"; }
	// Access changes seen while reserving one tenant's items in a run before it is left out.
	private const CHANGES = 3;
	// Immediate processing of what a user waits for on the message page (now()): at most this many calls at the same time
	// per user, per tenant and in the whole installation; beyond them the item stays for the cron. Time a request may take.
	public const SLOTS = ['user' => 1, 'tenant' => 3, 'installation' => 6];
	public const INTERACTIVE_TIME = 120;
	// Seconds a request of a waiting user waits for a free slot before it is left to the cron: long enough for about three
	// calls of other users (5 to 10 seconds each), so a tenant's colleagues asking together are answered in the page.
	public const SLOT_WAIT = 30;

	public function __construct(private Zend_Db_Adapter_Abstract $db) {}

	/**
	 * @param callable(int, array): ?DEEC_Ai_Provider $providers the access of a tenant (Mail_Service_Ai::access()) as a
	 *        provider, or null when its key cannot be opened now
	 * @return array{calls: int, done: int, failed: int, manual: int, discarded: int, waiting: int, queued: int, limited: int, stopped: ?string, blocked: array<string, string>, suggested: array}
	 *         stopped: 'disabled' while the operator stops every analysis; blocked: tenant id => reason; suggested: the
	 *         reply suggestions written first, within the same calls per run (Mail_Service_Suggest::run()); prepared: those
	 *         prepared without a request after the checks of new messages, before those of existing ones
	 */
	public function run(callable $providers): array
	{
		$settings = Mail_Service_Ai::settings();
		$result = ['calls' => 0, 'done' => 0, 'failed' => 0, 'manual' => 0, 'discarded' => $this->clean(), 'waiting' => 0, 'queued' => 0, 'limited' => 0,
			'stopped' => $settings['stop'] !== null ? 'disabled' : null, 'blocked' => []];
		$calls = $full = $bulk = $cache = $changes = [];
		// The own key of a tenant is opened once per run and stored key, for suggestions and checks alike.
		$open = static function (int $client, array $access) use (&$cache, $providers): ?DEEC_Ai_Provider {
			$slot = $client . ':' . $access['keyid'];
			if (!array_key_exists($slot, $cache)) $cache[$slot] = $providers($client, $access);
			return $cache[$slot];
		};
		// A suggestion was asked for by someone waiting on the message page: written before checks, never while stopped,
		// within half of the run (rounded up), so new messages and single checks never wait behind a crowd of requests;
		// what the checks leave of the run goes to further suggestions below.
		$result['suggested'] = $result['stopped'] === null ? Mail_Service_Suggest::run($this->db, $open, intdiv($settings['run'] + 1, 2), $result['blocked']) : null;
		$result['calls'] = (int)($result['suggested']['calls'] ?? 0);
		// Checks of new messages ($stock false), then of existing and ticked ones.
		$check = function (bool $stock) use (&$result, &$calls, &$full, &$bulk, &$changes, $open, $settings): void {
			while ($result['stopped'] === null && $result['calls'] < $settings['run'] && ($next = $this->next($calls, $full, $bulk, $result['blocked'], $stock))) {
				[$job, $access] = $next;
				$client = (int)$job['clientid'];
				$provider = $open($client, $access);
				if (!$provider instanceof DEEC_Ai_Provider) {
					$result['blocked'][$client] = 'key';
					continue;
				}
				try { $outcome = $this->process($job, $access, $provider, $called, $error); }
				catch (Throwable $fault) { $outcome = $this->internal($job, $fault, (bool)$called); }
				if ($outcome === 'limit') $full[] = $client;
				if ($outcome === 'bulk') $bulk[] = $client;
				if ($outcome === 'changed' && ($changes[$client] = ($changes[$client] ?? 0) + 1) >= self::CHANGES) $full[] = $client;
				if ($called) {
					$result['calls']++;
					$calls[$client] = ($calls[$client] ?? 0) + 1;
				}
				if (in_array($outcome, ['done', 'failed', 'manual', 'discarded'], true)) $result[$outcome]++;
				if ($error !== null) $result['blocked'][$client] = $error;
			}
		};
		$check(false);
		// Replies prepared without a request (Mail_Service_Suggest::run(), prepare) right after the checks of new messages.
		$result['prepared'] = $result['stopped'] === null && $result['calls'] < $settings['run'] ? Mail_Service_Suggest::run($this->db, $open, $settings['run'] - $result['calls'], $result['blocked'], true) : null;
		$result['calls'] += (int)($result['prepared']['calls'] ?? 0);
		$check(true);
		if ($result['stopped'] === null && $result['calls'] < $settings['run'] && (int)$result['suggested']['queued'] > 0) {
			$more = Mail_Service_Suggest::run($this->db, $open, $settings['run'] - $result['calls'], $result['blocked']);
			foreach (['calls', 'done', 'failed', 'manual', 'discarded'] as $key) $result['suggested'][$key] += $more[$key];
			$result['suggested']['queued'] = $more['queued'];
			$result['calls'] += $more['calls'];
		}
		$today = gmdate('Y-m-d');
		foreach ($this->db->fetchAll("SELECT a.clientid, SUM(a.state = 'waiting') AS waiting, SUM(a.state = 'queued') AS queued, SUM(a.origin IN ('bulk', 'select')) AS bulk, COALESCE(MAX(u.calls), 0) AS calls"
			. " FROM mailai a LEFT JOIN mailaiusage u ON u.clientid = a.clientid AND u.day = ? WHERE a.state IN ('waiting', 'queued') GROUP BY a.clientid", [$today]) as $row) {
			$result['waiting'] += (int)$row['waiting'];
			$result['queued'] += (int)$row['queued'];
			$daily = Mail_Service_Ai::access($this->db, (int)$row['clientid'])['daily'];
			// Checks within the share (existing and ticked messages) wait while it is used; the others while the daily limit is.
			if ((int)$row['calls'] >= $daily) $result['limited'] += (int)$row['waiting'] + (int)$row['queued'] - (int)$row['bulk'];
			if ((int)$row['calls'] >= Mail_Service_Ai::bulkDaily($daily)) $result['limited'] += (int)$row['bulk'];
		}
		return $result;
	}

	/**
	 * Checks the message $messageId at once that the user $userId just asked to check (Mail_Model_Inbox::analyse(): a
	 * manual check, new or repeated) instead of waiting for the cron, in the same way (process()): only that request's item
	 * while it is still unsent, with the tenant's own access and within its daily limit; never while the operator stopped
	 * the service or the access is paused. An item someone else (the cron, another window) reserved first is left to them.
	 * @param callable(int, array): ?DEEC_Ai_Provider $providers as for run()
	 * A fault of DEWAWI ends the check as failed (internal()); a request that ends without an outcome after it reserved the
	 * call (a fault of the database, a fatal error, the time limit) leaves it as unclear at once (abandon()) instead of
	 * running until the worker's clean-up. Neither is repeated on its own: whether the call was billed is unclear.
	 * @return string done, failed, waiting, manual, discarded, kept or gone (see process()); limit, changed, stopped, paused,
	 *         key or busy (no free slot, interactive()): the item stays for the cron
	 */
	public function now(int $clientId, int $userId, int $messageId, callable $providers): string
	{
		if (Mail_Service_Ai::settings()['stop'] !== null) return 'stopped';
		$job = $this->db->fetchRow("SELECT id, clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, bulkid, state, generation, attempts FROM mailai"
			. " WHERE clientid = ? AND mailmessageid = ? AND requestedby = ? AND origin = 'manual' AND state = 'waiting' AND attempts = 0 AND nextattempt IS NULL", [$clientId, $messageId, $userId]);
		if (!$job) return 'gone';
		$access = Mail_Service_Ai::access($this->db, $clientId);
		if (!$access['active']) return 'gone';
		if (isset(self::pauses($this->db)[$clientId])) return 'paused';
		[$called, $ended] = [false, false];
		register_shutdown_function(function () use ($job, &$called, &$ended): void {
			if ($called && !$ended) try { $this->abandon($job); } catch (Throwable) {}
		});
		return self::interactive($this->db, $clientId, $userId, function () use ($job, $access, $providers, &$called, &$ended): string {
			try {
				$provider = $providers((int)$job['clientid'], $access);
				$outcome = $provider instanceof DEEC_Ai_Provider ? $this->process($job, $access, $provider, $called) : 'key';
			} catch (Throwable $fault) { $outcome = $this->internal($job, $fault, $called); }
			$ended = true;
			return $outcome;
		});
	}

	/**
	 * Runs $work for a user who waits for it (now(), Mail_Service_Suggest::now()) in a free slot (SLOTS: named locks of the
	 * database server, per installation, released at the end and when the connection ends), so a crowd of requests never
	 * holds more calls than that; while all are taken it waits up to SLOT_WAIT seconds for one (a call of another user
	 * usually ends by then; no slot is held while waiting, and only one request of a user waits). The request goes on when the
	 * user leaves the page and may take up to INTERACTIVE_TIME seconds (the provider's time limit and the reading before
	 * and after it).
	 * @return string what $work returns, busy when no slot became free
	 */
	public static function interactive(Zend_Db_Adapter_Abstract $db, int $clientId, int $userId, callable $work): string
	{
		$base = 'dewawi-ai-' . substr(hash('sha256', (string)$db->fetchOne('SELECT DATABASE()')), 0, 16);
		$held = [];
		$take = static function (string $name, int $count) use ($db, &$held): bool {
			for ($slot = 0; $slot < $count; $slot++) {
				if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$name . $slot]) === 1) { $held[] = $name . $slot; return true; }
			}
			return false;
		};
		$release = static function () use ($db, &$held): void {
			foreach ($held as $name) $db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
			$held = [];
		};
		$waiter = "$base-w$userId";
		$waiting = false;
		$leave = static function () use ($db, $waiter, &$waiting): void {
			if ($waiting) $db->fetchOne('SELECT RELEASE_LOCK(?)', [$waiter]);
			$waiting = false;
		};
		// Also after a fatal error (the time limit), where finally does not run and a persistent connection would keep the locks.
		register_shutdown_function(static function () use ($release, $leave): void { try { $release(); $leave(); } catch (Throwable) {} });
		try {
			$until = microtime(true) + self::SLOT_WAIT;
			while (!$take("$base-u$userId-", self::SLOTS['user']) || !$take("$base-c$clientId-", self::SLOTS['tenant']) || !$take("$base-i-", self::SLOTS['installation'])) {
				$release();
				// One request of a user waits at a time: another one is left to the cron at once instead of keeping a web
				// process per message.
				$waiting = $waiting || (int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$waiter]) === 1;
				if (!$waiting || microtime(true) >= $until) return 'busy';
				usleep(200000);
			}
			$leave();
			ignore_user_abort(true);
			set_time_limit(self::INTERACTIVE_TIME);
			return $work();
		} finally {
			$release();
			$leave();
		}
	}

	/**
	 * One item with the provider of its tenant's access ($access as read before): dropped when the message or the request
	 * no longer allows it, manual when the AI cannot read it, otherwise reserved (one call of the daily limit) and sent; the
	 * cron (run()) and an immediate check of one message (now()) take the same way. $called: whether a call was made;
	 * $error: an error of the access, which pauses the tenant.
	 * @return string limit, bulk, changed or gone (not reserved, the item stays as it is), discarded, manual, done, failed,
	 *         waiting (a retry is due later) or kept (changed meanwhile by someone else)
	 */
	private function process(array $job, array $access, DEEC_Ai_Provider $provider, ?bool &$called = null, ?string &$error = null): string
	{
		[$called, $error] = [false, null];
		$client = (int)$job['clientid'];
		$message = $this->db->fetchRow('SELECT id, clientid, mailboxid, subject, bodytext, bodyhtml, attachmentcount, rawsha256, rawpath, rawsize, receivedutc FROM mailmessage WHERE clientid = ? AND id = ?',
			[$client, (int)$job['mailmessageid']]);
		$skipped = $message ? $this->refused($job, $job['state']) : 'deleted';
		if ($skipped !== null) return $this->finish($job, $job['state'], ['state' => 'discarded', 'error' => $skipped]) ? 'discarded' : 'kept';
		$input = Mail_Service_Ai::input(Mail_Model_Inbox::readable($message));
		if ($input['status'] === 'manual') return $this->finish($job, $job['state'], ['state' => 'manual', 'error' => $input['reason']]) ? 'manual' : 'kept';
		$day = gmdate('Y-m-d');
		$reserved = $this->reserve($job, $day, $access);
		if ($reserved !== 'ok') return $reserved;
		$called = true;
		$response = $provider->structured(Mail_Service_Ai::instruction(), $input['content'], Mail_Service_Ai::schema(), Mail_Service_Ai::MAX_TOKENS);
		$violation = null;
		$hint = $response['status'] === 'ok' ? Mail_Service_Ai::validate($response['data'], $input['text'], $violation) : null;
		$status = $response['status'] === 'ok' && $hint === null ? 'invalid' : $response['status'];
		// Why an answer was unusable, as a fixed code: never content, sender, model output or key.
		$detail = $status === 'invalid' ? ($violation ?? $response['reason'] ?? null) : null;
		$usage = $response['usage'] ?? null;
		$this->db->query('UPDATE mailaiusage SET failures = failures + ?, inputtokens = inputtokens + ?, outputtokens = outputtokens + ? WHERE clientid = ? AND day = ?',
			[$status === 'ok' ? 0 : 1, (int)($usage['input'] ?? 0), (int)($usage['output'] ?? 0), $client, $day]);
		if ($status !== 'ok') $this->db->query('INSERT INTO mailaifailure (clientid, day, error, detail, count) VALUES (?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE count = count + 1',
			[$client, $day, $status, (string)$detail]);
		$job['attempts'] = (int)$job['attempts'] + 1;
		if ($status === 'ok') {
			// The result replaces an earlier one only now; a repeated check that fails or is dropped leaves it as it was.
			$skipped = $this->refused($job, 'running', $access);
			$kept = $skipped === null && $this->finish($job, 'running', ['state' => 'done', 'error' => null, 'nextattempt' => null, 'checked' => gmdate('Y-m-d H:i:s')]
				+ self::columns($hint, (string)$message['receivedutc'], Mail_Service_Deadline::zone($this->db, $client))
				+ ['truncated' => $input['truncated'] ? 1 : 0, 'model' => $provider->model(), 'version' => Mail_Service_Ai::VERSION, 'inputtokens' => $usage['input'] ?? null, 'outputtokens' => $usage['output'] ?? null]);
			if ($kept) return 'done';
			return $this->finish($job, 'running', ['state' => 'discarded', 'error' => $skipped]) ? 'discarded' : 'kept';
		}
		if (!in_array($status, self::MESSAGE_ERRORS, true)) $error = $status;
		if (in_array($status, DEEC_Ai_Provider::RETRYABLE, true) && $job['attempts'] < self::ATTEMPTS) {
			$next = max(time() + self::BACKOFF[$job['attempts'] - 1], $status === 'ratelimit' ? (int)($response['retry'] ?? 0) : 0);
			$this->finish($job, 'running', ['state' => 'waiting', 'error' => $status, 'nextattempt' => gmdate('Y-m-d H:i:s', $next)]);
			return 'waiting';
		}
		return $this->finish($job, 'running', ['state' => 'failed', 'error' => $status, 'detail' => $detail]) ? 'failed' : 'kept';
	}

	/**
	 * The stored columns of a usable answer $hint (Mail_Service_Ai::validate()) of a message received at $receivedUtc: the
	 * hint and the day its deadline names in the tenant time zone $zone. Also for the replay of stored answers of the real
	 * check of the mail sorting quality (tests/mail/quality/real-check.php), which runs them through today's processing.
	 */
	public static function columns(array $hint, string $receivedUtc, DateTimeZone $zone): array
	{
		return ['category' => $hint['category'], 'priority' => $hint['priority'], 'reply' => $hint['reply'], 'replykind' => $hint['replykind'], 'summary' => $hint['summary'],
			'nextstep' => $hint['nextstep'], 'deadline' => $hint['deadline'] !== '' ? $hint['deadline'] : null, 'omitted' => $hint['omitted'] ? implode(',', $hint['omitted']) : null,
			'duedate' => $hint['deadline'] !== '' ? Mail_Service_Deadline::resolve($hint['deadline'], $receivedUtc, $zone) : null];
	}

	/**
	 * A fault of DEWAWI in one check (not of the database) ends that check only: failed with a fixed reason and nothing of
	 * the error; aborted before the call was reserved ($called false, nothing was sent or counted), internal after it, when
	 * it is counted with the failures of the day and not repeated on its own (whether the call was billed is unclear).
	 * detail: code (an error of the program) or runtime (an exception). An earlier result stays; further checks go on. A
	 * fault of the database is rethrown. @return string failed, or kept when the check changed meanwhile
	 */
	private function internal(array $job, Throwable $fault, bool $called): string
	{
		if ($fault instanceof Zend_Db_Exception || $fault instanceof PDOException || $this->db->getConnection()->inTransaction()) throw $fault;
		$detail = $fault instanceof Error ? 'code' : 'runtime';
		// For the operator where it happened, never a message text or content.
		error_log('Mail AI check ended by an internal fault: ' . get_class($fault) . ' at ' . basename($fault->getFile()) . ':' . $fault->getLine());
		if ($called) {
			$day = gmdate('Y-m-d');
			$this->db->query('UPDATE mailaiusage SET failures = failures + 1 WHERE clientid = ? AND day = ?', [(int)$job['clientid'], $day]);
			$this->db->query("INSERT INTO mailaifailure (clientid, day, error, detail, count) VALUES (?, ?, 'internal', ?, 1) ON DUPLICATE KEY UPDATE count = count + 1",
				[(int)$job['clientid'], $day, $detail]);
		}
		return $this->db->update('mailai', ['state' => 'failed', 'error' => $called ? 'internal' : 'aborted', 'detail' => $detail, 'nextattempt' => null, 'finished' => gmdate('Y-m-d H:i:s')],
			['id = ?' => (int)$job['id'], 'generation = ?' => (int)$job['generation'], "state IN ('queued', 'waiting', 'running')"]) ? 'failed' : 'kept';
	}

	// A check this request reserved and left without an outcome: unclear, as the clean-up would leave it later (clean()). A
	// transaction a fatal error left open is rolled back first, or the change would end with it.
	private function abandon(array $job): void
	{
		if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
		$this->db->update('mailai', ['state' => 'failed', 'error' => 'unclear', 'detail' => null, 'nextattempt' => null, 'finished' => gmdate('Y-m-d H:i:s')],
			['id = ?' => (int)$job['id'], 'generation = ?' => (int)$job['generation'], 'state = ?' => 'running']);
	}

	/**
	 * Expired waiting work, interrupted calls and work that is no longer allowed: of tenants without an active access
	 * (also while the operator stops the service, so nothing old is sent when it is enabled again), of removed mailboxes,
	 * of personal mailboxes without their owner's release (Mail_Service_Ai::released()) or of a mailbox whose mode no
	 * longer covers it. A check of existing messages stops for the same reasons and when the user who started it may no
	 * longer edit the mailbox; its remaining messages are dropped, and one without open messages is done. Queued messages
	 * never expire: they are reserved only when there is room. The release is read without locks and the items are then
	 * ended by id, state and generation, so a request made meanwhile stays. Each keeps its reason (SKIPPED) in error; a
	 * message of a check of existing messages whose starter may no longer edit the mailbox as rights. @return int discarded items
	 */
	private function clean(): int
	{
		$now = gmdate('Y-m-d H:i:s');
		$this->db->query("UPDATE mailai SET state = 'failed', error = 'expired', detail = NULL, finished = ? WHERE state = 'waiting' AND requested < ?", [$now, gmdate('Y-m-d H:i:s', time() - self::EXPIRE)]);
		$this->db->query("UPDATE mailai SET state = 'failed', error = 'unclear', detail = NULL, finished = ? WHERE state = 'running' AND started < ?", [$now, gmdate('Y-m-d H:i:s', time() - self::STALE)]);
		$inactive = array_values(array_filter(array_map('intval', $this->db->fetchCol("SELECT clientid FROM mailai WHERE state IN ('waiting', 'queued') UNION SELECT clientid FROM mailaibulk WHERE state = 'active'")),
			fn(int $client) => !Mail_Service_Ai::access($this->db, $client)['active']));
		$tenant = static fn(string $alias) => $inactive ? "$alias.clientid IN (" . implode(',', $inactive) . ')' : '0 = 1';
		$gone = "b.deleted = 1 OR b.aimode NOT IN ('manual', 'auto') OR NOT " . Mail_Service_Ai::released('b');
		$editor = 'EXISTS (SELECT 1 FROM mailboxuser e JOIN user eu ON eu.id = e.userid AND eu.clientid = e.clientid AND eu.activated = 1 AND eu.deleted = 0'
			. " WHERE e.clientid = k.clientid AND e.mailboxid = k.mailboxid AND e.userid = k.requestedby AND (b.type = 'shared' AND e.canwork = 1 OR b.type = 'personal' AND b.owneruserid = k.requestedby))";
		$stopped = array_map('intval', $this->db->fetchCol("SELECT k.id FROM mailaibulk k JOIN mailbox b ON b.clientid = k.clientid AND b.id = k.mailboxid WHERE k.state = 'active' AND ({$tenant('k')} OR $gone OR NOT $editor)"));
		if ($stopped) $this->db->query("UPDATE mailaibulk SET state = 'stopped', finished = ? WHERE state = 'active' AND id IN (" . implode(',', $stopped) . ')', [$now]);
		$discarded = 0;
		$items = $this->db->fetchAll("SELECT a.id, a.state, a.generation, CASE WHEN {$tenant('a')} THEN 'access' WHEN b.deleted = 1 THEN 'mailbox' WHEN $gone OR a.origin = 'auto' AND b.aimode <> 'auto' THEN 'mode' WHEN k.id IS NOT NULL AND NOT $editor THEN 'rights' ELSE 'stopped' END AS reason"
			. ' FROM mailai a JOIN mailbox b ON b.clientid = a.clientid AND b.id = a.mailboxid LEFT JOIN mailaibulk k ON k.id = a.bulkid'
			. " WHERE a.state IN ('waiting', 'queued') AND ({$tenant('a')} OR $gone OR (a.origin = 'auto' AND b.aimode <> 'auto') OR (a.origin = 'bulk' AND (k.id IS NULL OR k.state <> 'active')))");
		$reasons = [];
		foreach ($items as $item) $reasons[$item['reason']][] = $item;
		foreach ($reasons as $reason => $list) foreach (array_chunk($list, 500) as $chunk) {
			$keys = implode(' OR ', array_map(static fn(array $item) => '(id = ' . (int)$item['id'] . ' AND generation = ' . (int)$item['generation'] . ' AND state = \'' . ($item['state'] === 'queued' ? 'queued' : 'waiting') . '\')', $chunk));
			$discarded += $this->db->query("UPDATE mailai SET state = 'discarded', error = ?, detail = NULL, finished = ? WHERE $keys", [$reason, $now])->rowCount();
		}
		$this->db->query("UPDATE mailaibulk k SET k.state = 'done', k.finished = ? WHERE k.state = 'active' AND NOT EXISTS (SELECT 1 FROM mailai a WHERE a.bulkid = k.id AND a.bulkstate IS NULL AND a.state IN ('queued', 'waiting', 'running'))", [$now]);
		return $discarded;
	}

	/**
	 * The next item of the tenant with an active, unpaused and not blocked access and the fewest calls in this run, then
	 * due waiting work first, then the fewest calls today, below its daily limit; with that access, read now. Within the
	 * tenant the oldest due waiting item comes first; messages of a check of existing messages only while the tenant has
	 * room for them ($bulk: tenants without): due retries first, then queued ones, the newest by date of receipt first (ties:
	 * the latest stored); without $stock only waiting work of new messages. @return array{0: array, 1: array}|null
	 */
	private function next(array $calls, array $full, array $bulk, array &$blocked, bool $stock = true): ?array
	{
		$now = gmdate('Y-m-d H:i:s');
		$first = "a.state = 'waiting' AND a.origin NOT IN ('bulk', 'select')";
		$rows = $this->db->fetchAll("SELECT a.clientid, MIN(IF($first, a.requested, NULL)) AS oldest, SUM($first) AS waiting, SUM(a.origin IN ('bulk', 'select')) AS bulk, COALESCE(MAX(u.calls), 0) AS today FROM mailai a"
			. " LEFT JOIN mailaiusage u ON u.clientid = a.clientid AND u.day = ? WHERE (a.state = 'waiting' AND (a.nextattempt IS NULL OR a.nextattempt <= ?)) OR a.state = 'queued' GROUP BY a.clientid",
			[gmdate('Y-m-d'), $now]);
		$pauses = self::pauses($this->db);
		$candidates = [];
		foreach ($rows as $row) {
			$client = (int)$row['clientid'];
			if (in_array($client, $full, true)) continue;
			$access = Mail_Service_Ai::access($this->db, $client);
			$queued = $stock && (int)$row['bulk'] && !in_array($client, $bulk, true) && (int)$row['today'] < Mail_Service_Ai::bulkDaily($access['daily']);
			if (!$access['active'] || isset($blocked[$client]) || (int)$row['today'] >= $access['daily'] || !(int)$row['waiting'] && !$queued) continue;
			if (isset($pauses[$client])) { $blocked[$client] = 'paused'; continue; }
			$candidates[] = $row + ['access' => $access, 'queued' => $queued];
		}
		if (!$candidates) return null;
		$key = static fn(array $row) => [$calls[(int)$row['clientid']] ?? 0, (int)$row['waiting'] > 0 ? 0 : 1, (int)$row['today'], $row['oldest'] ?? '9999', (int)$row['clientid']];
		usort($candidates, static fn(array $a, array $b) => $key($a) <=> $key($b));
		[$client, $columns] = [(int)$candidates[0]['clientid'], 'id, clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, bulkid, state, generation, attempts'];
		$due = "clientid = ? AND state = 'waiting' AND (nextattempt IS NULL OR nextattempt <= ?)";
		// Queued messages: ticked ones before a check of existing messages, each by the date of receipt shown in the list,
		// newest first (an initial import may store old mail last).
		$queued = 'SELECT a.' . str_replace(', ', ', a.', $columns) . " FROM mailai a JOIN mailmessage m ON m.clientid = a.clientid AND m.id = a.mailmessageid"
			. " WHERE a.clientid = ? AND a.state = 'queued' ORDER BY a.origin = 'bulk', m.receivedutc DESC, m.id DESC LIMIT 1";
		$job = $this->db->fetchRow("SELECT $columns FROM mailai WHERE $due AND origin NOT IN ('bulk', 'select') ORDER BY requested, id LIMIT 1", [$client, $now])
			?: ($candidates[0]['queued'] ? ($this->db->fetchRow("SELECT $columns FROM mailai WHERE $due AND origin IN ('bulk', 'select') ORDER BY requested, id LIMIT 1", [$client, $now])
				?: $this->db->fetchRow($queued, [$client])) : false);
		return $job ? [$job, $candidates[0]['access']] : null;
	}

	/**
	 * Why the item in this state and generation may no longer be processed, null while it may (SKIPPED: a fixed reason,
	 * stored with the dropped item): with $access, the tenant's access still active and unchanged (before sending,
	 * reserve() checks it); the unchanged message in its mailbox, shared, or personal and released by its owner
	 * (Mail_Service_Ai::released()), in a mode that covers it; in its INBOX (in a personal mailbox only the INBOX on the
	 * server); an automatic item only while it is on the server and, in a shared mailbox, while the request is open or in
	 * progress; a requested one only while the requesting user is an active editor of the shared mailbox or the owner of
	 * the personal one; a message of a check of existing messages also only while it is on the server and, before sending,
	 * while that check is active (a result of a call already made when it was stopped is kept). gone: the item itself
	 * changed meanwhile (another generation or state), so it is not ended here.
	 */
	private function refused(array $job, string $state, ?array $access = null): ?string
	{
		$now = $access ? Mail_Service_Ai::access($this->db, (int)$job['clientid']) : null;
		if ($now && (!$now['active'] || $now['keyid'] !== $access['keyid'])) return 'access';
		$auto = $job['origin'] === 'auto';
		$row = $this->db->fetchRow('SELECT m.id AS message, m.mailboxid = a.mailboxid AND m.rawsha256 = a.rawsha256 AS same, b.deleted = 0 AS mailbox, '
			. ($auto ? "b.aimode = 'auto'" : "b.aimode IN ('manual', 'auto')") . ' AND ' . Mail_Service_Ai::released('b') . " AS covered,"
			. " m.folder = 'INBOX' OR m.folder IS NULL AND b.type = 'shared' AS inbox, m.serverremoved IS NULL AND m.serverdeleted IS NULL AS present, b.type = 'personal' OR m.workstate IN ('open', 'progress') AS unhandled,"
			. ' EXISTS (SELECT 1 FROM mailboxuser e JOIN user eu ON eu.id = e.userid AND eu.clientid = e.clientid AND eu.activated = 1 AND eu.deleted = 0'
			. " WHERE e.clientid = m.clientid AND e.mailboxid = m.mailboxid AND e.userid = a.requestedby AND (b.type = 'shared' AND e.canwork = 1 OR b.type = 'personal' AND b.owneruserid = a.requestedby)) AS editor,"
			. " EXISTS (SELECT 1 FROM mailaibulk k WHERE k.id = a.bulkid AND k.state = 'active') AS bulk"
			. ' FROM mailai a LEFT JOIN mailmessage m ON m.clientid = a.clientid AND m.id = a.mailmessageid LEFT JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid'
			. ' WHERE a.id = ? AND a.state = ? AND a.generation = ?', [(int)$job['id'], $state, (int)$job['generation']]);
		if (!$row) return 'gone';
		$on = static fn(string $name): bool => (int)$row[$name] === 1;
		return match (true) {
			$row['message'] === null => 'deleted',
			!$on('same') => 'changed',
			!$on('mailbox') => 'mailbox',
			!$on('covered') => 'mode',
			!$on('inbox') => 'moved',
			($auto || $job['origin'] === 'bulk') && !$on('present') => 'removed',
			$auto && !$on('unhandled') => 'handled',
			!$auto && !$on('editor') => 'rights',
			$job['origin'] === 'bulk' && $state !== 'running' && !$on('bulk') => 'stopped',
			default => null,
		};
	}

	/**
	 * Reserves the item and one call of the daily limit, while the access it will be sent with is still the tenant's,
	 * switched on and with the same key (the row is read with a shared lock, so a change by an administrator waits or
	 * comes first).
	 * A message of a check of existing messages, queued or waiting for a retry, is reserved only below the tenant's share
	 * for such checks; a queued one's request time becomes the time it was scheduled, from which a later retry may expire.
	 * @return string ok, limit (daily limit of the tenant reached), bulk (no room for queued messages today), changed (the access changed) or gone (no longer waiting in this generation)
	 */
	private function reserve(array $job, string $day, array $access): string
	{
		$client = (int)$job['clientid'];
		// The day's row exists before the reservation starts, created by a statement of its own: a reservation that ends
		// without a start (gone, limit) never rolls back a new row, as two reservations waiting for that row could then deadlock.
		$this->db->query('INSERT INTO mailaiusage (clientid, day) VALUES (?, ?) ON DUPLICATE KEY UPDATE calls = calls', [$client, $day]);
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT enabled, dailylimit, SHA2(credential, 256) AS keyid FROM mailaiaccess WHERE clientid = ? LOCK IN SHARE MODE', [$client]);
			if (!$row || (int)$row['enabled'] !== 1 || $row['keyid'] === null || $row['keyid'] !== $access['keyid']) {
				$this->db->rollBack();
				return 'changed';
			}
			// The day's row is locked exclusively at once (INSERT IGNORE would share it, and two reservations at the same moment
			// deadlocked when both raised that lock for the update).
			$this->db->query('INSERT INTO mailaiusage (clientid, day) VALUES (?, ?) ON DUPLICATE KEY UPDATE calls = calls', [$client, $day]);
			$used = (int)$this->db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ? FOR UPDATE', [$client, $day]);
			// The daily limit in effect now, also when it was just lowered.
			$daily = (int)$row['dailylimit'];
			if ($used >= $daily || in_array($job['origin'], Mail_Service_Ai::SHARED, true) && $used >= Mail_Service_Ai::bulkDaily($daily)) {
				$this->db->rollBack();
				return $used >= $daily ? 'limit' : 'bulk';
			}
			$now = gmdate('Y-m-d H:i:s');
			// Assignments apply from left to right: the request time is set while the state still reads 'queued'.
			$started = $this->db->query("UPDATE mailai SET requested = IF(state = 'queued', ?, requested), state = 'running', attempts = attempts + 1, started = ? WHERE id = ? AND state = ? AND generation = ?",
				[$now, $now, (int)$job['id'], $job['state'], (int)$job['generation']])->rowCount();
			if (!$started) {
				$this->db->rollBack();
				return 'gone';
			}
			$this->db->query('UPDATE mailaiusage SET calls = calls + 1 WHERE clientid = ? AND day = ?', [$client, $day]);
			$this->db->commit();
			return 'ok';
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	// Time zone of a tenant (its configuration), for the day a deadline names; UTC when none is set.
	// Ends or returns the item only while it is still in this state and generation. @return int 1 when changed
	private function finish(array $job, string $state, array $values): int
	{
		$values += ['finished' => gmdate('Y-m-d H:i:s'), 'detail' => null];
		return $this->db->update('mailai', $values, ['id = ' . (int)$job['id'], $this->db->quoteInto('state = ?', $state), 'generation = ' . (int)$job['generation']]);
	}

	/**
	 * Pauses after an error that affects every call of an access, until their end, per tenant id. Errors from before the
	 * last change of the access, or of items dropped by such a change (new key, switched off), do not pause it.
	 * @return array<int, array{reason: string, until: int}>
	 */
	public static function pauses(Zend_Db_Adapter_Abstract $db): array
	{
		$ends = [];
		$add = static function (int $client, string $changed, string $at, string $reason, int $until) use (&$ends): void {
			if ($at < $changed || $until <= time()) return;
			if (!isset($ends[$client]) || $until > $ends[$client]['until']) $ends[$client] = ['reason' => $reason, 'until' => $until];
		};
		foreach ($db->fetchAll("SELECT a.clientid, a.error, MAX(a.finished) AS at, x.modified AS changed FROM mailai a JOIN mailaiaccess x ON x.clientid = a.clientid"
			. " WHERE a.error IN ('auth', 'tls', 'server', 'network', 'timeout') AND a.finished > ? AND a.state <> 'discarded' GROUP BY a.clientid, a.error, x.modified", [gmdate('Y-m-d H:i:s', time() - max(self::PAUSE))]) as $row) {
			$add((int)$row['clientid'], $row['changed'], $row['at'], $row['error'], strtotime($row['at'] . ' UTC') + self::PAUSE[$row['error']]);
		}
		foreach ($db->fetchAll("SELECT a.clientid, MAX(a.nextattempt) AS until, MAX(a.finished) AS at, x.modified AS changed FROM mailai a JOIN mailaiaccess x ON x.clientid = a.clientid"
			. " WHERE a.state = 'waiting' AND a.error = 'ratelimit' GROUP BY a.clientid, x.modified") as $row) {
			$add((int)$row['clientid'], $row['changed'], (string)$row['at'], 'ratelimit', strtotime($row['until'] . ' UTC'));
		}
		return $ends;
	}

	/**
	 * Why waiting work of a tenant ($bulk: messages of a check of existing messages) is not processed now: none (the daily
	 * limit leaves no share for such checks), paused, limit (daily limit, or the share for such checks, reached until the
	 * next UTC day) or null.
	 */
	public static function delay(Zend_Db_Adapter_Abstract $db, int $clientId, bool $bulk = false): ?string
	{
		$access = Mail_Service_Ai::access($db, $clientId);
		if ($bulk && Mail_Service_Ai::bulkDaily($access['daily']) === 0) return 'none';
		if (isset(self::pauses($db)[$clientId])) return 'paused';
		$calls = (int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ?', [$clientId, gmdate('Y-m-d')]);
		return $calls >= ($bulk ? Mail_Service_Ai::bulkDaily($access['daily']) : $access['daily']) ? 'limit' : null;
	}

	/**
	 * State without any network access and without opening a key: the operator's stop, work items, errors (failed items
	 * also by the reason of an unusable answer), and per tenant with an access, open work or usage today whether it has an
	 * access, whether it is active, whether a key is stored, the daily limit and the share of it for checks of existing
	 * messages, today's usage, today's failed calls by error and reason, and a pause.
	 */
	public function status(): array
	{
		$settings = Mail_Service_Ai::settings();
		$pauses = self::pauses($this->db);
		$usage = [];
		foreach ($this->db->fetchAll('SELECT clientid, calls, failures, inputtokens, outputtokens FROM mailaiusage WHERE day = ? ORDER BY clientid', [gmdate('Y-m-d')]) as $row) {
			$usage[(int)$row['clientid']] = array_map('intval', array_diff_key($row, ['clientid' => 0]));
		}
		$failures = [];
		foreach ($this->db->fetchAll('SELECT clientid, error, detail, count FROM mailaifailure WHERE day = ? ORDER BY clientid, error, detail', [gmdate('Y-m-d')]) as $row) {
			$failures[(int)$row['clientid']][self::reason($row['error'], $row['detail'])] = (int)$row['count'];
		}
		$ids = array_unique(array_merge(array_map('intval', $this->db->fetchCol('SELECT clientid FROM mailaiaccess')),
			array_map('intval', $this->db->fetchCol("SELECT DISTINCT clientid FROM mailai WHERE state IN ('waiting', 'queued', 'running')")), array_keys($usage)));
		sort($ids);
		$tenants = [];
		foreach ($ids as $id) {
			$access = Mail_Service_Ai::access($this->db, $id);
			$pause = $pauses[$id] ?? null;
			$tenants[(string)$id] = ['access' => $access['source'] ?? 'none', 'active' => $access['active'], 'key' => $access['source'] === 'own' ? ($access['stored'] ? 'stored' : 'removed') : null,
				'calls_per_day' => $access['daily'], 'bulk_per_day' => Mail_Service_Ai::bulkDaily($access['daily']), 'today' => $usage[$id] ?? ['calls' => 0, 'failures' => 0, 'inputtokens' => 0, 'outputtokens' => 0],
				'failures_today' => $failures[$id] ?? [],
				'paused' => $pause ? ['reason' => $pause['reason'], 'until' => gmdate('Y-m-d\TH:i:s\Z', $pause['until'])] : null];
		}
		return ['stopped' => $settings['stop'], 'model' => Mail_Service_Ai::MODEL, 'calls_per_run' => $settings['run'],
			'items' => array_map('intval', $this->db->fetchPairs('SELECT state, COUNT(*) FROM mailai GROUP BY state ORDER BY state')),
			'errors' => array_map('intval', $this->db->fetchPairs("SELECT error, COUNT(*) FROM mailai WHERE state IN ('failed', 'manual', 'waiting') AND error IS NOT NULL GROUP BY error ORDER BY error")),
			'reasons' => array_map('intval', $this->db->fetchPairs("SELECT CONCAT(error, '.', detail), COUNT(*) FROM mailai WHERE state = 'failed' AND detail IS NOT NULL GROUP BY error, detail ORDER BY error, detail")),
			'skipped' => array_map('intval', $this->db->fetchPairs('SELECT ' . self::skipped() . " AS reason, COUNT(*) FROM mailai a WHERE state = 'discarded' GROUP BY reason ORDER BY reason")),
			'suggestions' => array_map('intval', $this->db->fetchPairs('SELECT state, COUNT(*) FROM mailsuggest GROUP BY state ORDER BY state')),
			'tenants' => $tenants];
	}

	/** Key of a counted failure: the error, and for an unusable answer its reason (invalid.max_tokens). */
	public static function reason(string $error, ?string $detail): string { return $detail !== null && $detail !== '' ? $error . '.' . $detail : $error; }
}
