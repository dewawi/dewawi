<?php

/**
 * Background processing of AI hints (application/cli/mail-ai.php), one message per call. A work item is reserved in a
 * short transaction (state, generation and the tenant's daily count), the call runs without any database lock and its
 * result is taken over only when the item is still the running one of the same generation and the tenant, the mailbox
 * mode, the message and, for a requested check, the requesting editor still allow it; otherwise the result is dropped.
 * Calls are limited per run and per tenant and UTC day; failed calls count. Tenants take turns: the one with the fewest
 * calls in this run and today goes first. Errors that affect every call pause the processing; an answer that may have
 * been processed (unclear) is never repeated automatically.
 */
final class Mail_Service_AiWorker
{
	public const ATTEMPTS = 3;
	private const EXPIRE = 86400;
	private const STALE = 600;
	private const BACKOFF = [120, 600];
	private const PAUSE = ['auth' => 900, 'tls' => 900, 'server' => 300, 'network' => 300, 'timeout' => 300];
	// Errors of one message; any other error ends the run.
	private const MESSAGE_ERRORS = ['invalid', 'refused', 'request'];

	public function __construct(private Zend_Db_Adapter_Abstract $db) {}

	/** @return array{calls: int, done: int, failed: int, manual: int, discarded: int, waiting: int, limited: int, stopped: ?string} */
	public function run(?DEEC_Ai_Provider $provider): array
	{
		$settings = Mail_Service_Ai::settings();
		$result = ['calls' => 0, 'done' => 0, 'failed' => 0, 'manual' => 0, 'discarded' => $this->clean($settings), 'waiting' => 0, 'limited' => 0, 'stopped' => null];
		if (!$settings['enabled']) $result['stopped'] = 'disabled';
		elseif ($provider === null) $result['stopped'] = 'key';
		elseif (self::pause($this->db)) $result['stopped'] = 'paused';
		$calls = $full = [];
		while ($result['stopped'] === null && $result['calls'] < $settings['run'] && ($job = $this->next($settings, $calls, $full))) {
			$client = (int)$job['clientid'];
			$message = $this->db->fetchRow('SELECT id, clientid, mailboxid, subject, bodytext, bodyhtml, attachmentcount, rawsha256, rawpath, rawsize FROM mailmessage WHERE clientid = ? AND id = ?',
				[$client, (int)$job['mailmessageid']]);
			if (!$message || !$this->allowed($job, 'waiting')) {
				$result['discarded'] += $this->finish($job, 'waiting', ['state' => 'discarded']);
				continue;
			}
			$input = Mail_Service_Ai::input(Mail_Model_Inbox::readable($message));
			if ($input['status'] === 'manual') {
				$result['manual'] += $this->finish($job, 'waiting', ['state' => 'manual', 'error' => $input['reason']]);
				continue;
			}
			$day = gmdate('Y-m-d');
			$reserved = $this->reserve($job, $day, $settings['daily']);
			if ($reserved === 'limit') $full[] = $client;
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
				$kept = $this->allowed($job, 'running') && $this->finish($job, 'running', ['state' => 'done', 'error' => null, 'nextattempt' => null, 'category' => $hint['category'], 'priority' => $hint['priority'],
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
			if (!in_array($status, self::MESSAGE_ERRORS, true)) $result['stopped'] = $status;
		}
		$today = gmdate('Y-m-d');
		foreach ($this->db->fetchAll("SELECT a.clientid, COUNT(*) AS waiting, COALESCE(MAX(u.calls), 0) AS calls FROM mailai a LEFT JOIN mailaiusage u ON u.clientid = a.clientid AND u.day = ?"
			. " WHERE a.state = 'waiting' GROUP BY a.clientid", [$today]) as $row) {
			$result['waiting'] += (int)$row['waiting'];
			if ((int)$row['calls'] >= $settings['daily']) $result['limited'] += (int)$row['waiting'];
		}
		return $result;
	}

	/**
	 * Expired waiting work, interrupted calls and work that is no longer allowed: of tenants not enabled (also while the
	 * service is off, so nothing old is sent when it is enabled again), of removed mailboxes or of a mailbox whose mode no
	 * longer covers it. @return int discarded items
	 */
	private function clean(array $settings): int
	{
		$now = gmdate('Y-m-d H:i:s');
		$this->db->query("UPDATE mailai SET state = 'failed', error = 'expired', finished = ? WHERE state = 'waiting' AND requested < ?", [$now, gmdate('Y-m-d H:i:s', time() - self::EXPIRE)]);
		$this->db->query("UPDATE mailai SET state = 'failed', error = 'unclear', finished = ? WHERE state = 'running' AND started < ?", [$now, gmdate('Y-m-d H:i:s', time() - self::STALE)]);
		$tenant = $settings['enabled'] ? $this->db->quoteInto('a.clientid NOT IN (?)', $settings['clients']) : '1 = 1';
		return $this->db->query("UPDATE mailai a JOIN mailbox b ON b.clientid = a.clientid AND b.id = a.mailboxid SET a.state = 'discarded', a.finished = ?"
			. " WHERE a.state = 'waiting' AND ($tenant OR b.deleted = 1 OR b.type <> 'shared' OR b.aimode NOT IN ('manual', 'auto') OR (a.origin = 'auto' AND b.aimode <> 'auto'))", [$now])->rowCount();
	}

	// The oldest due item of the enabled tenant with the fewest calls in this run, then today, below its daily limit.
	private function next(array $settings, array $calls, array $full): ?array
	{
		$clients = array_values(array_diff($settings['clients'], $full));
		if (!$clients) return null;
		$now = gmdate('Y-m-d H:i:s');
		$rows = $this->db->fetchAll("SELECT a.clientid, MIN(a.requested) AS oldest, COALESCE(MAX(u.calls), 0) AS today FROM mailai a LEFT JOIN mailaiusage u ON u.clientid = a.clientid AND u.day = ?"
			. " WHERE a.state = 'waiting' AND " . $this->db->quoteInto('a.clientid IN (?)', $clients) . ' AND (a.nextattempt IS NULL OR a.nextattempt <= ?) GROUP BY a.clientid', [gmdate('Y-m-d'), $now]);
		$rows = array_filter($rows, static fn(array $row) => (int)$row['today'] < $settings['daily']);
		if (!$rows) return null;
		usort($rows, static fn(array $a, array $b) => [$calls[(int)$a['clientid']] ?? 0, (int)$a['today'], $a['oldest'], (int)$a['clientid']] <=> [$calls[(int)$b['clientid']] ?? 0, (int)$b['today'], $b['oldest'], (int)$b['clientid']]);
		return $this->db->fetchRow("SELECT id, clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, generation, attempts FROM mailai WHERE clientid = ? AND state = 'waiting'"
			. ' AND (nextattempt IS NULL OR nextattempt <= ?) ORDER BY requested, id LIMIT 1', [(int)$rows[0]['clientid'], $now]) ?: null;
	}

	/**
	 * Whether the item in this state and generation may still be processed: tenant enabled, mailbox shared and in a mode
	 * that covers it, the unchanged message in its INBOX; an automatic item only while the request is open or in progress
	 * and on the server, a requested one only while the requesting user is an active editor of the mailbox.
	 */
	private function allowed(array $job, string $state): bool
	{
		if (!Mail_Service_Ai::enabled((int)$job['clientid'])) return false;
		$origin = $job['origin'] === 'auto' ? "b.aimode = 'auto' AND m.workstate IN ('open', 'progress') AND m.serverremoved IS NULL"
			: "b.aimode IN ('manual', 'auto') AND EXISTS (SELECT 1 FROM mailboxuser e JOIN user eu ON eu.id = e.userid AND eu.clientid = e.clientid AND eu.activated = 1 AND eu.deleted = 0"
				. ' WHERE e.clientid = m.clientid AND e.mailboxid = m.mailboxid AND e.userid = a.requestedby AND e.canwork = 1)';
		return (bool)$this->db->fetchOne('SELECT 1 FROM mailai a JOIN mailmessage m ON m.clientid = a.clientid AND m.id = a.mailmessageid AND m.mailboxid = a.mailboxid AND m.rawsha256 = a.rawsha256'
			. " JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid WHERE a.id = ? AND a.state = ? AND a.generation = ? AND b.deleted = 0 AND b.type = 'shared'"
			. " AND (m.folder = 'INBOX' OR m.folder IS NULL) AND $origin", [(int)$job['id'], $state, (int)$job['generation']]);
	}

	/** @return string ok, limit (daily limit of the tenant reached) or gone (no longer waiting in this generation) */
	private function reserve(array $job, string $day, int $daily): string
	{
		$this->db->beginTransaction();
		try {
			$this->db->query('INSERT IGNORE INTO mailaiusage (clientid, day) VALUES (?, ?)', [(int)$job['clientid'], $day]);
			if ((int)$this->db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ? FOR UPDATE', [(int)$job['clientid'], $day]) >= $daily) {
				$this->db->rollBack();
				return 'limit';
			}
			$started = $this->db->query("UPDATE mailai SET state = 'running', attempts = attempts + 1, started = ? WHERE id = ? AND state = 'waiting' AND generation = ?",
				[gmdate('Y-m-d H:i:s'), (int)$job['id'], (int)$job['generation']])->rowCount();
			if (!$started) {
				$this->db->rollBack();
				return 'gone';
			}
			$this->db->query('UPDATE mailaiusage SET calls = calls + 1 WHERE clientid = ? AND day = ?', [(int)$job['clientid'], $day]);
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

	/** Pause after an error that affects every call, until its end: @return array{reason: string, until: int}|null */
	public static function pause(Zend_Db_Adapter_Abstract $db): ?array
	{
		$pause = null;
		$ends = [];
		foreach ($db->fetchPairs("SELECT error, MAX(finished) FROM mailai WHERE error IN ('auth', 'tls', 'server', 'network', 'timeout') GROUP BY error") as $error => $finished) {
			$ends[$error] = strtotime($finished . ' UTC') + self::PAUSE[$error];
		}
		$limit = $db->fetchOne("SELECT MAX(nextattempt) FROM mailai WHERE state = 'waiting' AND error = 'ratelimit'");
		if ($limit) $ends['ratelimit'] = strtotime($limit . ' UTC');
		foreach ($ends as $reason => $until) if ($until > time() && ($pause === null || $until > $pause['until'])) $pause = ['reason' => $reason, 'until' => $until];
		return $pause;
	}

	/** Why waiting work of a tenant is not processed now, for the message view: paused, limit (daily limit) or null. */
	public static function delay(Zend_Db_Adapter_Abstract $db, int $clientId): ?string
	{
		if (self::pause($db)) return 'paused';
		$calls = (int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ?', [$clientId, gmdate('Y-m-d')]);
		return $calls >= Mail_Service_Ai::settings()['daily'] ? 'limit' : null;
	}

	/** State without any network access: work items, errors, today's calls and tokens per tenant, pause, limits. */
	public function status(): array
	{
		$settings = Mail_Service_Ai::settings();
		$pause = self::pause($this->db);
		$today = [];
		foreach ($this->db->fetchAll('SELECT clientid, calls, failures, inputtokens, outputtokens FROM mailaiusage WHERE day = ? ORDER BY clientid', [gmdate('Y-m-d')]) as $row) {
			$today[(int)$row['clientid']] = array_map('intval', array_diff_key($row, ['clientid' => 0]));
		}
		return ['enabled' => $settings['enabled'], 'clients' => $settings['clients'], 'model' => Mail_Service_Ai::MODEL, 'calls_per_run' => $settings['run'], 'calls_per_day' => $settings['daily'],
			'items' => array_map('intval', $this->db->fetchPairs('SELECT state, COUNT(*) FROM mailai GROUP BY state ORDER BY state')),
			'errors' => array_map('intval', $this->db->fetchPairs("SELECT error, COUNT(*) FROM mailai WHERE state IN ('failed', 'manual', 'waiting') AND error IS NOT NULL GROUP BY error ORDER BY error")),
			'today' => $today, 'paused' => $pause ? ['reason' => $pause['reason'], 'until' => gmdate('Y-m-d\TH:i:s\Z', $pause['until'])] : null];
	}
}
