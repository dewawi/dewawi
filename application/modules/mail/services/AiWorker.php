<?php

/**
 * Background processing of AI hints (application/cli/mail-ai.php), one message per call. Each item is sent with the
 * access of its own tenant (Mail_Service_Ai::access()): its own key or the operator's earlier release, never another
 * tenant's. A work item is reserved in a short transaction (state, generation, the tenant's daily count and the access
 * it is sent with), the call runs without any database lock and its result is taken over only when the item is still
 * the running one of the same generation and the access, the mailbox mode, the message and, for a requested check, the
 * requesting editor still allow it; otherwise the result is dropped. Calls are limited per run and per tenant and UTC
 * day; failed calls count. Tenants take turns: the one with the fewest calls in this run and today goes first. Within
 * a tenant new arrivals and requested checks go first; queued messages of a check of existing messages (E4.1b, origin
 * 'bulk') follow only while the tenant has room below its share of the daily limit for them (Mail_Service_Ai::bulkDaily())
 * and are reserved straight from the queue, so they never expire while they wait for room. Errors
 * that affect every call of an access pause that access only (tenants of the operator's key together); other tenants
 * go on. An answer that may have been processed (unclear) is never repeated automatically.
 */
final class Mail_Service_AiWorker
{
	public const ATTEMPTS = 3;
	private const EXPIRE = 86400;
	private const STALE = 600;
	private const BACKOFF = [120, 600];
	private const PAUSE = ['auth' => 900, 'tls' => 900, 'server' => 300, 'network' => 300, 'timeout' => 300];
	// Errors of one message; any other error pauses the access of the item.
	private const MESSAGE_ERRORS = ['invalid', 'refused', 'request'];
	// Access changes seen while reserving one tenant's items in a run before it is left out.
	private const CHANGES = 3;

	public function __construct(private Zend_Db_Adapter_Abstract $db) {}

	/**
	 * @param callable(int, array): ?DEEC_Ai_Provider $providers the access of a tenant (Mail_Service_Ai::access()) as a
	 *        provider, or null when it cannot be used now (key file missing, own key cannot be opened)
	 * @return array{calls: int, done: int, failed: int, manual: int, discarded: int, waiting: int, queued: int, limited: int, stopped: ?string, blocked: array<string, string>}
	 *         stopped: 'disabled' while the operator stops every analysis; blocked: access ('legacy' or tenant id) => reason
	 */
	public function run(callable $providers): array
	{
		$settings = Mail_Service_Ai::settings();
		$result = ['calls' => 0, 'done' => 0, 'failed' => 0, 'manual' => 0, 'discarded' => $this->clean(), 'waiting' => 0, 'queued' => 0, 'limited' => 0,
			'stopped' => $settings['stop'] !== null ? 'disabled' : null, 'blocked' => []];
		$calls = $full = $bulk = $cache = $changes = [];
		while ($result['stopped'] === null && $result['calls'] < $settings['run'] && ($next = $this->next($calls, $full, $bulk, $result['blocked']))) {
			[$job, $access] = $next;
			$client = (int)$job['clientid'];
			$group = self::group($client, $access);
			$slot = $group . ':' . $access['keyid'];
			if (!array_key_exists($slot, $cache)) $cache[$slot] = $providers($client, $access);
			if (!$cache[$slot] instanceof DEEC_Ai_Provider) {
				$result['blocked'][$group] = 'key';
				continue;
			}
			$provider = $cache[$slot];
			$message = $this->db->fetchRow('SELECT id, clientid, mailboxid, subject, bodytext, bodyhtml, attachmentcount, rawsha256, rawpath, rawsize FROM mailmessage WHERE clientid = ? AND id = ?',
				[$client, (int)$job['mailmessageid']]);
			if (!$message || !$this->allowed($job, $job['state'])) {
				$result['discarded'] += $this->finish($job, $job['state'], ['state' => 'discarded']);
				continue;
			}
			$input = Mail_Service_Ai::input(Mail_Model_Inbox::readable($message));
			if ($input['status'] === 'manual') {
				$result['manual'] += $this->finish($job, $job['state'], ['state' => 'manual', 'error' => $input['reason']]);
				continue;
			}
			$day = gmdate('Y-m-d');
			$reserved = $this->reserve($job, $day, $access);
			if ($reserved === 'limit') $full[] = $client;
			if ($reserved === 'bulk') $bulk[] = $client;
			if ($reserved === 'changed' && ($changes[$client] = ($changes[$client] ?? 0) + 1) >= self::CHANGES) $full[] = $client;
			if ($reserved !== 'ok') continue;
			$result['calls']++;
			$calls[$client] = ($calls[$client] ?? 0) + 1;
			$response = $provider->structured(Mail_Service_Ai::instruction(), $input['content'], Mail_Service_Ai::schema(), Mail_Service_Ai::MAX_TOKENS);
			$hint = $response['status'] === 'ok' ? Mail_Service_Ai::validate($response['data'], $input['text']) : null;
			$status = $response['status'] === 'ok' && $hint === null ? 'invalid' : $response['status'];
			$usage = $response['usage'] ?? null;
			$this->db->query('UPDATE mailaiusage SET failures = failures + ?, inputtokens = inputtokens + ?, outputtokens = outputtokens + ? WHERE clientid = ? AND day = ?',
				[$status === 'ok' ? 0 : 1, (int)($usage['input'] ?? 0), (int)($usage['output'] ?? 0), $client, $day]);
			$job['attempts'] = (int)$job['attempts'] + 1;
			if ($status === 'ok') {
				$kept = $this->allowed($job, 'running', $access) && $this->finish($job, 'running', ['state' => 'done', 'error' => null, 'nextattempt' => null, 'category' => $hint['category'], 'priority' => $hint['priority'],
					'reply' => $hint['reply'], 'summary' => $hint['summary'], 'nextstep' => $hint['nextstep'], 'deadline' => $hint['deadline'] !== '' ? $hint['deadline'] : null,
					'truncated' => $input['truncated'] ? 1 : 0, 'model' => $provider->model(), 'version' => Mail_Service_Ai::VERSION,
					'inputtokens' => $usage['input'] ?? null, 'outputtokens' => $usage['output'] ?? null]);
				if ($kept) $result['done']++;
				else $result['discarded'] += $this->finish($job, 'running', ['state' => 'discarded']);
				continue;
			}
			if (in_array($status, DEEC_Ai_Provider::RETRYABLE, true) && $job['attempts'] < self::ATTEMPTS) {
				$next = max(time() + self::BACKOFF[$job['attempts'] - 1], $status === 'ratelimit' ? (int)($response['retry'] ?? 0) : 0);
				$this->finish($job, 'running', ['state' => 'waiting', 'error' => $status, 'nextattempt' => gmdate('Y-m-d H:i:s', $next)]);
			} else $result['failed'] += $this->finish($job, 'running', ['state' => 'failed', 'error' => $status]);
			if (!in_array($status, self::MESSAGE_ERRORS, true)) $result['blocked'][$group] = $status;
		}
		$today = gmdate('Y-m-d');
		foreach ($this->db->fetchAll("SELECT a.clientid, SUM(a.state = 'waiting') AS waiting, SUM(a.state = 'queued') AS queued, COALESCE(MAX(u.calls), 0) AS calls FROM mailai a"
			. " LEFT JOIN mailaiusage u ON u.clientid = a.clientid AND u.day = ? WHERE a.state IN ('waiting', 'queued') GROUP BY a.clientid", [$today]) as $row) {
			$result['waiting'] += (int)$row['waiting'];
			$result['queued'] += (int)$row['queued'];
			$daily = Mail_Service_Ai::access($this->db, (int)$row['clientid'])['daily'];
			if ((int)$row['calls'] >= $daily) $result['limited'] += (int)$row['waiting'];
			if ((int)$row['calls'] >= Mail_Service_Ai::bulkDaily($daily)) $result['limited'] += (int)$row['queued'];
		}
		return $result;
	}

	/** Access an item is sent with: 'legacy' for every tenant of the operator's key, else the tenant id. */
	public static function group(int $clientId, array $access): string { return $access['source'] === 'legacy' ? 'legacy' : (string)$clientId; }

	/**
	 * Expired waiting work, interrupted calls and work that is no longer allowed: of tenants without an active access
	 * (also while the operator stops the service, so nothing old is sent when it is enabled again), of removed mailboxes
	 * or of a mailbox whose mode no longer covers it. A check of existing messages stops for the same reasons and when the
	 * editor who started it may no longer edit the mailbox; its remaining messages are dropped, and one without open
	 * messages is done. Queued messages never expire: they are reserved only when there is room. @return int discarded items
	 */
	private function clean(): int
	{
		$now = gmdate('Y-m-d H:i:s');
		$this->db->query("UPDATE mailai SET state = 'failed', error = 'expired', finished = ? WHERE state = 'waiting' AND requested < ?", [$now, gmdate('Y-m-d H:i:s', time() - self::EXPIRE)]);
		$this->db->query("UPDATE mailai SET state = 'failed', error = 'unclear', finished = ? WHERE state = 'running' AND started < ?", [$now, gmdate('Y-m-d H:i:s', time() - self::STALE)]);
		$inactive = array_values(array_filter(array_map('intval', $this->db->fetchCol("SELECT clientid FROM mailai WHERE state IN ('waiting', 'queued') UNION SELECT clientid FROM mailaibulk WHERE state = 'active'")),
			fn(int $client) => !Mail_Service_Ai::access($this->db, $client)['active']));
		$tenant = static fn(string $alias) => $inactive ? "$alias.clientid IN (" . implode(',', $inactive) . ')' : '0 = 1';
		$this->db->query("UPDATE mailaibulk k JOIN mailbox b ON b.clientid = k.clientid AND b.id = k.mailboxid SET k.state = 'stopped', k.finished = ? WHERE k.state = 'active' AND ({$tenant('k')}"
			. " OR b.deleted = 1 OR b.type <> 'shared' OR b.aimode NOT IN ('manual', 'auto') OR NOT EXISTS (SELECT 1 FROM mailboxuser e JOIN user eu ON eu.id = e.userid AND eu.clientid = e.clientid"
			. ' AND eu.activated = 1 AND eu.deleted = 0 WHERE e.clientid = k.clientid AND e.mailboxid = k.mailboxid AND e.userid = k.requestedby AND e.canwork = 1))', [$now]);
		$discarded = $this->db->query("UPDATE mailai a JOIN mailbox b ON b.clientid = a.clientid AND b.id = a.mailboxid LEFT JOIN mailaibulk k ON k.id = a.bulkid SET a.state = 'discarded', a.finished = ?"
			. " WHERE a.state IN ('waiting', 'queued') AND ({$tenant('a')} OR b.deleted = 1 OR b.type <> 'shared' OR b.aimode NOT IN ('manual', 'auto') OR (a.origin = 'auto' AND b.aimode <> 'auto')"
			. " OR (a.origin = 'bulk' AND (k.id IS NULL OR k.state <> 'active')))", [$now])->rowCount();
		$this->db->query("UPDATE mailaibulk k SET k.state = 'done', k.finished = ? WHERE k.state = 'active' AND NOT EXISTS (SELECT 1 FROM mailai a WHERE a.bulkid = k.id AND a.state IN ('queued', 'waiting', 'running'))", [$now]);
		return $discarded;
	}

	/**
	 * The next item of the tenant with an active, unpaused and not blocked access and the fewest calls in this run, then
	 * due waiting work first, then the fewest calls today, below its daily limit; with that access, read now. Within the
	 * tenant the oldest due waiting item comes first; queued messages of a check of existing messages (newest first) only
	 * while the tenant has room for them ($bulk: tenants without). @return array{0: array, 1: array}|null
	 */
	private function next(array $calls, array $full, array $bulk, array &$blocked): ?array
	{
		$now = gmdate('Y-m-d H:i:s');
		$rows = $this->db->fetchAll("SELECT a.clientid, MIN(IF(a.state = 'waiting', a.requested, NULL)) AS oldest, SUM(a.state = 'waiting') AS waiting, COALESCE(MAX(u.calls), 0) AS today FROM mailai a"
			. " LEFT JOIN mailaiusage u ON u.clientid = a.clientid AND u.day = ? WHERE (a.state = 'waiting' AND (a.nextattempt IS NULL OR a.nextattempt <= ?)) OR a.state = 'queued' GROUP BY a.clientid",
			[gmdate('Y-m-d'), $now]);
		$pauses = self::pauses($this->db);
		$candidates = [];
		foreach ($rows as $row) {
			$client = (int)$row['clientid'];
			if (in_array($client, $full, true)) continue;
			$access = Mail_Service_Ai::access($this->db, $client);
			$group = self::group($client, $access);
			$queued = !in_array($client, $bulk, true) && (int)$row['today'] < Mail_Service_Ai::bulkDaily($access['daily']);
			if (!$access['active'] || isset($blocked[$group]) || (int)$row['today'] >= $access['daily'] || !(int)$row['waiting'] && !$queued) continue;
			if (isset($pauses[$group])) { $blocked[$group] = 'paused'; continue; }
			$candidates[] = $row + ['access' => $access, 'queued' => $queued];
		}
		if (!$candidates) return null;
		$key = static fn(array $row) => [$calls[(int)$row['clientid']] ?? 0, (int)$row['waiting'] > 0 ? 0 : 1, (int)$row['today'], $row['oldest'] ?? '9999', (int)$row['clientid']];
		usort($candidates, static fn(array $a, array $b) => $key($a) <=> $key($b));
		[$client, $columns] = [(int)$candidates[0]['clientid'], 'id, clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, bulkid, state, generation, attempts'];
		$job = $this->db->fetchRow("SELECT $columns FROM mailai WHERE clientid = ? AND state = 'waiting' AND (nextattempt IS NULL OR nextattempt <= ?) ORDER BY requested, id LIMIT 1", [$client, $now])
			?: ($candidates[0]['queued'] ? $this->db->fetchRow("SELECT $columns FROM mailai WHERE clientid = ? AND state = 'queued' ORDER BY mailmessageid DESC LIMIT 1", [$client]) : false);
		return $job ? [$job, $candidates[0]['access']] : null;
	}

	/**
	 * Whether the item in this state and generation may still be processed: with $access, the tenant's access still
	 * active and unchanged (before sending, reserve() checks it); mailbox shared and in a mode that covers it, the
	 * unchanged message in its INBOX; an automatic item only while the request is open or in progress and on the server,
	 * a requested one only while the requesting user is an active editor of the mailbox; a message of a check of existing
	 * messages also only while it is on the server and, before sending, while that check is active (a result of a call
	 * already made when it was stopped is kept).
	 */
	private function allowed(array $job, string $state, ?array $access = null): bool
	{
		$now = $access ? Mail_Service_Ai::access($this->db, (int)$job['clientid']) : null;
		if ($now && (!$now['active'] || $now['source'] !== $access['source'] || $now['keyid'] !== $access['keyid'])) return false;
		$origin = $job['origin'] === 'auto' ? "b.aimode = 'auto' AND m.workstate IN ('open', 'progress') AND m.serverremoved IS NULL"
			: "b.aimode IN ('manual', 'auto') AND EXISTS (SELECT 1 FROM mailboxuser e JOIN user eu ON eu.id = e.userid AND eu.clientid = e.clientid AND eu.activated = 1 AND eu.deleted = 0"
				. ' WHERE e.clientid = m.clientid AND e.mailboxid = m.mailboxid AND e.userid = a.requestedby AND e.canwork = 1)';
		if ($job['origin'] === 'bulk') $origin .= ' AND m.serverremoved IS NULL' . ($state === 'running' ? '' : " AND EXISTS (SELECT 1 FROM mailaibulk k WHERE k.id = a.bulkid AND k.state = 'active')");
		return (bool)$this->db->fetchOne('SELECT 1 FROM mailai a JOIN mailmessage m ON m.clientid = a.clientid AND m.id = a.mailmessageid AND m.mailboxid = a.mailboxid AND m.rawsha256 = a.rawsha256'
			. " JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid WHERE a.id = ? AND a.state = ? AND a.generation = ? AND b.deleted = 0 AND b.type = 'shared'"
			. " AND (m.folder = 'INBOX' OR m.folder IS NULL) AND $origin", [(int)$job['id'], $state, (int)$job['generation']]);
	}

	/**
	 * Reserves the item and one call of the daily limit, while the access it will be sent with is still the tenant's,
	 * switched on and with the same key (the row is read with a shared lock, so a change by an administrator waits or
	 * comes first).
	 * A queued message of a check of existing messages is reserved only below the tenant's share for such checks; its
	 * request time becomes the time it was scheduled, from which a later retry may expire.
	 * @return string ok, limit (daily limit of the tenant reached), bulk (no room for queued messages today), changed (the access changed) or gone (no longer waiting in this generation)
	 */
	private function reserve(array $job, string $day, array $access): string
	{
		$client = (int)$job['clientid'];
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT enabled, dailylimit, SHA2(credential, 256) AS keyid FROM mailaiaccess WHERE clientid = ? LOCK IN SHARE MODE', [$client]);
			$same = $access['source'] === 'legacy' ? !$row : $row && (int)$row['enabled'] === 1 && $row['keyid'] !== null && $row['keyid'] === $access['keyid'];
			// The daily limit in effect now, also when it was just lowered.
			if ($row) $access['daily'] = (int)$row['dailylimit'];
			if (!$same) {
				$this->db->rollBack();
				return 'changed';
			}
			$this->db->query('INSERT IGNORE INTO mailaiusage (clientid, day) VALUES (?, ?)', [$client, $day]);
			$used = (int)$this->db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ? FOR UPDATE', [$client, $day]);
			if ($used >= $access['daily'] || $job['state'] === 'queued' && $used >= Mail_Service_Ai::bulkDaily($access['daily'])) {
				$this->db->rollBack();
				return $used >= $access['daily'] ? 'limit' : 'bulk';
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

	// Ends or returns the item only while it is still in this state and generation. @return int 1 when changed
	private function finish(array $job, string $state, array $values): int
	{
		$values += ['finished' => gmdate('Y-m-d H:i:s')];
		return $this->db->update('mailai', $values, ['id = ' . (int)$job['id'], $this->db->quoteInto('state = ?', $state), 'generation = ' . (int)$job['generation']]);
	}

	/**
	 * Pauses after an error that affects every call of an access, until their end, per access ('legacy' or tenant id).
	 * Errors from before the last change of an own access, or of items dropped by such a change (new key, switched off),
	 * do not pause it.
	 * @return array<string, array{reason: string, until: int}>
	 */
	public static function pauses(Zend_Db_Adapter_Abstract $db): array
	{
		$ends = [];
		$add = static function (int $client, ?string $changed, string $at, string $reason, int $until) use (&$ends): void {
			if ($changed !== null && $at < $changed || $until <= time()) return;
			$group = $changed === null ? 'legacy' : (string)$client;
			if (!isset($ends[$group]) || $until > $ends[$group]['until']) $ends[$group] = ['reason' => $reason, 'until' => $until];
		};
		foreach ($db->fetchAll("SELECT a.clientid, a.error, MAX(a.finished) AS at, x.modified AS changed FROM mailai a LEFT JOIN mailaiaccess x ON x.clientid = a.clientid"
			. " WHERE a.error IN ('auth', 'tls', 'server', 'network', 'timeout') AND a.finished > ? AND (x.clientid IS NULL OR a.state <> 'discarded') GROUP BY a.clientid, a.error, x.modified", [gmdate('Y-m-d H:i:s', time() - max(self::PAUSE))]) as $row) {
			$add((int)$row['clientid'], $row['changed'], $row['at'], $row['error'], strtotime($row['at'] . ' UTC') + self::PAUSE[$row['error']]);
		}
		foreach ($db->fetchAll("SELECT a.clientid, MAX(a.nextattempt) AS until, MAX(a.finished) AS at, x.modified AS changed FROM mailai a LEFT JOIN mailaiaccess x ON x.clientid = a.clientid"
			. " WHERE a.state = 'waiting' AND a.error = 'ratelimit' GROUP BY a.clientid, x.modified") as $row) {
			$add((int)$row['clientid'], $row['changed'], (string)$row['at'], 'ratelimit', strtotime($row['until'] . ' UTC'));
		}
		return $ends;
	}

	/**
	 * Why waiting work of a tenant ($bulk: queued messages of a check of existing messages) is not processed now: paused,
	 * limit (daily limit, or the share for such checks, reached until the next UTC day) or null.
	 */
	public static function delay(Zend_Db_Adapter_Abstract $db, int $clientId, bool $bulk = false): ?string
	{
		$access = Mail_Service_Ai::access($db, $clientId);
		if (isset(self::pauses($db)[self::group($clientId, $access)])) return 'paused';
		$calls = (int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ?', [$clientId, gmdate('Y-m-d')]);
		return $calls >= ($bulk ? Mail_Service_Ai::bulkDaily($access['daily']) : $access['daily']) ? 'limit' : null;
	}

	/**
	 * State without any network access and without opening a key: the operator's stop and earlier release, work items,
	 * errors, and per tenant with an access or open work its source, whether it is active, whether an own key is stored,
	 * the daily limit, today's usage and a pause.
	 */
	public function status(): array
	{
		$settings = Mail_Service_Ai::settings();
		$pauses = self::pauses($this->db);
		$usage = [];
		foreach ($this->db->fetchAll('SELECT clientid, calls, failures, inputtokens, outputtokens FROM mailaiusage WHERE day = ? ORDER BY clientid', [gmdate('Y-m-d')]) as $row) {
			$usage[(int)$row['clientid']] = array_map('intval', array_diff_key($row, ['clientid' => 0]));
		}
		$ids = array_unique(array_merge($settings['clients'], array_map('intval', $this->db->fetchCol('SELECT clientid FROM mailaiaccess')),
			array_map('intval', $this->db->fetchCol("SELECT DISTINCT clientid FROM mailai WHERE state IN ('waiting', 'running')")), array_keys($usage)));
		sort($ids);
		$tenants = [];
		foreach ($ids as $id) {
			$access = Mail_Service_Ai::access($this->db, $id);
			$pause = $pauses[self::group($id, $access)] ?? null;
			$tenants[(string)$id] = ['access' => $access['source'] ?? 'none', 'active' => $access['active'], 'key' => $access['source'] === 'own' ? ($access['stored'] ? 'stored' : 'removed') : null,
				'calls_per_day' => $access['daily'], 'today' => $usage[$id] ?? ['calls' => 0, 'failures' => 0, 'inputtokens' => 0, 'outputtokens' => 0],
				'paused' => $pause ? ['reason' => $pause['reason'], 'until' => gmdate('Y-m-d\TH:i:s\Z', $pause['until'])] : null];
		}
		return ['stopped' => $settings['stop'], 'legacy' => ['enabled' => $settings['enabled'], 'clients' => $settings['clients'], 'calls_per_day' => $settings['daily']],
			'model' => Mail_Service_Ai::MODEL, 'calls_per_run' => $settings['run'],
			'items' => array_map('intval', $this->db->fetchPairs('SELECT state, COUNT(*) FROM mailai GROUP BY state ORDER BY state')),
			'errors' => array_map('intval', $this->db->fetchPairs("SELECT error, COUNT(*) FROM mailai WHERE state IN ('failed', 'manual', 'waiting') AND error IS NOT NULL GROUP BY error ORDER BY error")),
			'tenants' => $tenants];
	}
}
