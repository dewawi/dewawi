<?php

/**
 * Own AI access of the administrator's home tenant (Admin > Künstliche Intelligenz): the tenant's own Anthropic key,
 * stored encrypted with the installation key (DEEC_Mail_Credentials, purpose 'anthropic', bound to tenant and service),
 * activation, daily limit, an optional connection test and the tenant's usage. Only an active administrator working in
 * the tenant of his own account may see or change it; tenant switches, shared parent or child data and mailbox rights
 * never widen it. Every change is a deliberate POST with the revision the form was built from: a stale form changes
 * nothing. The key is never returned, logged or shown; changes are logged without values.
 *
 * The first own entry of a tenant takes over nothing from before: in the same transaction its shared mailboxes are set
 * to off, so each needs a new release, and open checks are dropped, also while the operator stops the service (the page
 * names both beforehand). Switching off, removing or replacing the key drops waiting and running checks; a result that
 * arrives later is not taken over, and the calls stay counted. A pause, a new limit or another change of an existing
 * entry keeps the mailbox modes.
 */
final class Admin_Service_Ai
{
	// Seconds between two connection tests of a tenant.
	public const TEST_INTERVAL = 30;
	public const TESTS = ['ok', 'auth', 'permission', 'model', 'ratelimit', 'server', 'network', 'tls', 'timeout', 'invalid'];

	private Zend_Db_Adapter_Abstract $db;

	private function __construct(private int $clientId, private int $userId) { $this->db = Zend_Db_Table::getDefaultAdapter(); }

	/**
	 * The service for the current request, or null unless the user is an active, not deleted administrator (read now
	 * from the database) working in the tenant of his own account.
	 */
	public static function current(): ?self
	{
		$context = DEEC_Mail_Access::context();
		// The tenant's own setting: its administrators, operators or not, but only as the signed-in account itself.
		$identity = Zend_Auth::getInstance()->getIdentity();
		if (!$context || !is_object($identity) || (string)($identity->id ?? '') !== (string)$context[1]) return null;
		[$clientId, $userId] = $context;
		$admin = Zend_Db_Table::getDefaultAdapter()->fetchOne('SELECT 1 FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0 AND admin = 1', [$userId, $clientId]);
		return $admin ? new self($clientId, $userId) : null;
	}

	/**
	 * Reasons of unusable answers that the current check no longer gives: answers refused before their reason was recorded
	 * (before 1.2.0) and answers refused for a too long part (now left out, the hint is kept). Such failures are old, not new.
	 */
	public const EARLIER = ['invalid', 'invalid.length'];

	/**
	 * Everything the page shows: never a key or ciphertext. The statistics only with $statistics (asked for on the page):
	 * they read every AI result of the company.
	 */
	public function state(bool $statistics = false): array
	{
		$settings = Mail_Service_Ai::settings();
		$access = Mail_Service_Ai::access($this->db, $this->clientId);
		$row = $this->db->fetchRow('SELECT testresult, tested FROM mailaiaccess WHERE clientid = ?', [$this->clientId]) ?: ['testresult' => null, 'tested' => null];
		$today = gmdate('Y-m-d');
		$usage = static fn(?array $row): array => array_map('intval', $row ?: ['calls' => 0, 'failures' => 0, 'inputtokens' => 0, 'outputtokens' => 0]);
		$day = $usage($this->db->fetchRow('SELECT calls, failures, inputtokens, outputtokens FROM mailaiusage WHERE clientid = ? AND day = ?', [$this->clientId, $today]) ?: null);
		$month = $usage($this->db->fetchRow('SELECT COALESCE(SUM(calls), 0) AS calls, COALESCE(SUM(failures), 0) AS failures, COALESCE(SUM(inputtokens), 0) AS inputtokens,'
			. ' COALESCE(SUM(outputtokens), 0) AS outputtokens FROM mailaiusage WHERE clientid = ? AND day BETWEEN ? AND ?', [$this->clientId, gmdate('Y-m-01'), $today]) ?: null);
		// Failed calls by error and reason (fixed codes, no content), most frequent first.
		$reasons = fn(string $from) => array_map('intval', $this->db->fetchPairs("SELECT IF(detail = '', error, CONCAT(error, '.', detail)) AS reason, SUM(count) AS total FROM mailaifailure"
			. ' WHERE clientid = ? AND day BETWEEN ? AND ? GROUP BY error, detail ORDER BY total DESC, reason', [$this->clientId, $from, $today]));
		$mailboxes = $this->db->fetchAll("SELECT id, name, aimode FROM mailbox WHERE clientid = ? AND type = 'shared' AND deleted = 0 ORDER BY name, id", [$this->clientId]);
		// Results also while a repeated check of them is open or failed.
		$items = array_map('intval', $this->db->fetchPairs("SELECT state, COUNT(*) FROM mailai WHERE clientid = ? AND state IN ('queued', 'waiting', 'running') GROUP BY state", [$this->clientId]))
			+ ['done' => (int)$this->db->fetchOne('SELECT COUNT(*) FROM mailai WHERE clientid = ? AND checked IS NOT NULL', [$this->clientId])];
		// Messages without a result by their current state, apart from the calls per day: one message may have had several attempts.
		$open = array_map('intval', $this->db->fetchPairs("SELECT state, COUNT(*) FROM mailai WHERE clientid = ? AND state IN ('failed', 'manual') AND checked IS NULL GROUP BY state", [$this->clientId]));
		// The same messages by cause and the day of their last attempt: an unusable answer apart from a message that was never
		// sent (manual: credentials, only an attachment, no text), most frequent first. Checks dropped in the last 30 days
		// (discarded: no longer allowed or needed, Mail_Service_AiWorker::SKIPPED) by their reason, unrecorded before 1.2.2.
		$causes = $this->db->fetchAll("SELECT state, IF(state = 'discarded', " . Mail_Service_AiWorker::skipped() . ", IF(COALESCE(detail, '') = '', error, CONCAT(error, '.', detail))) AS reason,"
			. ' COUNT(*) AS total, MAX(COALESCE(finished, requested)) AS last FROM mailai a'
			. " WHERE clientid = ? AND checked IS NULL AND (state IN ('failed', 'manual') OR state = 'discarded' AND COALESCE(finished, requested) >= ?) GROUP BY state, reason ORDER BY state, total DESC, reason",
			[$this->clientId, gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
		$pause = Mail_Service_AiWorker::pauses($this->db)[$this->clientId] ?? null;
		$reasons = ['today' => $reasons($today), 'month' => $reasons(gmdate('Y-m-01'))];
		return ['client' => (string)$this->db->fetchOne('SELECT company FROM client WHERE id = ?', [$this->clientId]), 'stop' => $settings['stop'], 'access' => $access,
			// The operator's calls per run and the heartbeat of the background check, read only.
			'run' => $settings['run'], 'worker' => (new Mail_Model_Worker($this->db))->ai(),
			'test' => $access['source'] === 'own' && $access['stored'] ? $row : ['testresult' => null, 'tested' => null],
			// Whether the stored key opens with the installation key; it is decrypted for this only and not kept.
			'readable' => $access['source'] === 'own' && $access['stored'] && Mail_Service_Ai::provider($this->db, $this->clientId, (string)$access['keyid']) !== null,
			'today' => $day, 'month' => $month, 'day' => $today, 'reasons' => $reasons,
			// Failed calls without a stored cause: counted per day before their causes were (mailaifailure, since 17.12.2026).
			'unrecorded' => ['today' => max(0, $day['failures'] - array_sum($reasons['today'])), 'month' => max(0, $month['failures'] - array_sum($reasons['month']))], 'remaining' => max(0, $access['daily'] - $day['calls']),
			'mailboxes' => $mailboxes, 'released' => array_values(array_filter($mailboxes, static fn(array $box) => $box['aimode'] !== 'off')),
			'auto' => array_values(array_filter($mailboxes, static fn(array $box) => $box['aimode'] === 'auto')),
			// Personal mailboxes only as a number: their owners decide, administrators see no names or contents.
			'personal' => (int)$this->db->fetchOne("SELECT COUNT(*) FROM mailbox b WHERE b.clientid = ? AND b.type = 'personal' AND b.deleted = 0 AND b.aimode <> 'off' AND " . Mail_Service_Ai::released('b'), [$this->clientId]),
			'waiting' => ($items['queued'] ?? 0) + ($items['waiting'] ?? 0) + ($items['running'] ?? 0), 'done' => $items['done'] ?? 0, 'failed' => $open['failed'] ?? 0, 'manual' => $open['manual'] ?? 0, 'causes' => $causes, 'paused' => $pause['reason'] ?? null,
			// Names only of accounts of this tenant: an account moved to another tenant shows no profile data from there.
			// Reply guidelines (Mail_Service_Suggest): the text in effect and earlier versions without their text.
			'guideline' => Mail_Service_Suggest::guideline($this->db, $this->clientId), 'versions' => Mail_Service_Suggest::versions($this->db, $this->clientId),
			// Further sources for suggestions: the release of checked attachment text and the company knowledge in numbers.
			'sources' => Mail_Service_AttachmentText::released($this->db, $this->clientId),
			'knowledge' => $this->released(),
			'statistics' => $statistics ? $this->statistics($mailboxes) : null,
			'log' => $this->db->fetchAll('SELECT l.action, l.created, u.name AS actorname FROM mailaiaccesslog l LEFT JOIN user u ON u.id = l.actor AND u.clientid = l.clientid WHERE l.clientid = ? ORDER BY l.id DESC LIMIT 10',
				[$this->clientId])];
	}

	/**
	 * The statistics of the hints and reply suggestions (Mail_Model_Inbox::statistics(), Mail_Service_Suggest::statistics()) of
	 * the shared mailboxes $shared by name, of the personal mailboxes together (their number only: administrators see no
	 * names or contents of them) and of the company; rows without anything counted are left out, none at all when nothing is.
	 * Within the time of the request (Mail_Model_Inbox::statisticsUntil()); past it nothing at all, with timeout.
	 * @return array{rows: list<array{name: ?string, personal?: int, figures: array}>, total: ?array, timeout: bool}
	 */
	private function statistics(array $shared): array
	{
		$personal = array_map('intval', $this->db->fetchCol("SELECT id FROM mailbox WHERE clientid = ? AND type = 'personal' AND deleted = 0", [$this->clientId]));
		$ids = array_merge(array_map('intval', array_column($shared, 'id')), $personal);
		$until = Mail_Model_Inbox::statisticsUntil();
		try {
			$checks = Mail_Model_Inbox::statistics($this->db, $this->clientId, $ids, $until);
			$suggestions = Mail_Service_Suggest::statistics($this->db, $this->clientId, $ids, null, $until);
		} catch (DomainException $exception) {
			if ($exception->getMessage() !== 'MAIL_AI_STATISTICS_TIMEOUT') throw $exception;
			return ['rows' => [], 'total' => null, 'timeout' => true];
		}
		$add = static function (?array $sum, array $values) use (&$add): array {
			foreach ($values as $key => $value) $sum[$key] = is_array($value) ? $add($sum[$key] ?? null, $value) : ($sum[$key] ?? 0) + $value;
			return $sum;
		};
		$of = static fn(array $boxes): ?array => array_reduce($boxes, static fn(?array $sum, int $id) => $add($sum, $checks[$id] + $suggestions[$id]), null);
		$counted = static fn(?array $figures): bool => $figures !== null && $figures['old'] + $figures['new'] + $figures['open'] + $figures['expected'] + array_sum($figures['failures']) > 0;
		$rows = [];
		foreach ($shared as $box) if ($counted($figures = $of([(int)$box['id']]))) $rows[] = ['name' => (string)$box['name'], 'figures' => $figures];
		if ($counted($figures = $of($personal))) $rows[] = ['name' => null, 'personal' => count($personal), 'figures' => $figures];
		return ['rows' => $rows, 'total' => $rows ? $of($ids) : null, 'timeout' => false];
	}

	// Versions and how many of them answers and the external AI may use, as decided on them, their documents and folders.
	private function released(): array
	{
		$rights = (new Application_Service_Documents($this->db, $this->clientId, $this->userId))->rights();
		return ['files' => count($rights), 'customer' => count(array_filter($rights, static fn(array $right) => $right['answers'])),
			'external' => count(array_filter($rights, static fn(array $right) => $right['external']))];
	}

	/**
	 * Stores the form: optionally a new key (empty keeps the stored one), activation and daily limit.
	 * @throws DomainException with a message key
	 */
	public function save(int $revision, #[\SensitiveParameter] string $key, bool $enabled, string $limit): void
	{
		$daily = filter_var(trim($limit), FILTER_VALIDATE_INT, ['options' => ['min_range' => Mail_Service_Ai::DAILY[1], 'max_range' => Mail_Service_Ai::DAILY[2]]]);
		if ($daily === false) throw new DomainException('ADMIN_AI_LIMIT_INVALID');
		$key = trim($key);
		if ($key !== '' && !DEEC_Ai_Anthropic::valid($key)) throw new DomainException('ADMIN_AI_KEY_INVALID');
		if ($key !== '' && !DEEC_Mail_Credentials::ready($this->db)) throw new DomainException('ADMIN_AI_KEY_UNAVAILABLE');
		$this->change($revision, function (?array $row) use ($key, $enabled, $daily): array {
			if ($enabled && $key === '' && ($row['credential'] ?? null) === null) throw new DomainException('ADMIN_AI_KEY_REQUIRED');
			$values = ['enabled' => $enabled ? 1 : 0, 'dailylimit' => $daily];
			$actions = [];
			if (!$row) $actions[] = 'created';
			if ($key !== '') {
				$values += ['credential' => DEEC_Mail_Credentials::seal($this->db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context($this->clientId), $key), 'testresult' => null, 'tested' => null];
				$actions[] = ($row['credential'] ?? null) === null ? 'key_stored' : 'key_replaced';
			}
			if ((bool)($row['enabled'] ?? false) !== $enabled) $actions[] = $enabled ? 'enabled' : 'disabled';
			if ($row && (int)$row['dailylimit'] !== $daily) $actions[] = 'limit';
			if (!$row) $this->switchOff();
			// The first entry, a new key or switching off: nothing still waiting or running is sent or taken over with the earlier state.
			if (!$row || $key !== '' || !$enabled) $this->discard();
			return [$values, $actions];
		});
	}

	/** Removes the own key and switches the access off; the entry with its limit, usage and log stays. */
	public function remove(int $revision, bool $confirm): void
	{
		if (!$confirm) throw new DomainException('ADMIN_AI_REMOVE_CONFIRM');
		$this->change($revision, function (?array $row): array {
			if (($row['credential'] ?? null) === null) throw new DomainException('ADMIN_AI_KEY_NONE');
			$this->discard();
			return [['credential' => null, 'enabled' => 0, 'testresult' => null, 'tested' => null], ['key_removed'] + ((int)$row['enabled'] ? [1 => 'disabled'] : [])];
		});
	}

	/**
	 * Connection test of the stored own key, also before activation: one request for the model's metadata, no message
	 * content, no analysis and no daily quota. Refused while the operator stops the service and more often than every
	 * TEST_INTERVAL seconds. Its result is kept for this key only. @return string a value of TESTS
	 */
	public function test(int $revision): string
	{
		if (Mail_Service_Ai::settings()['stop'] !== null) throw new DomainException('ADMIN_AI_STOPPED');
		$now = gmdate('Y-m-d H:i:s');
		$claimed = $this->db->query('UPDATE mailaiaccess SET tested = ?, testresult = NULL WHERE clientid = ? AND revision = ? AND credential IS NOT NULL AND (tested IS NULL OR tested <= ?)',
			[$now, $this->clientId, $revision, gmdate('Y-m-d H:i:s', time() - self::TEST_INTERVAL)])->rowCount();
		if (!$claimed) {
			$row = $this->db->fetchRow('SELECT revision, credential IS NOT NULL AS stored FROM mailaiaccess WHERE clientid = ?', [$this->clientId]);
			throw new DomainException(!$row || !(int)$row['stored'] ? 'ADMIN_AI_KEY_NONE' : ((int)$row['revision'] !== $revision ? 'ADMIN_AI_STALE' : 'ADMIN_AI_TEST_WAIT'));
		}
		$keyid = (string)$this->db->fetchOne('SELECT SHA2(credential, 256) FROM mailaiaccess WHERE clientid = ? AND revision = ?', [$this->clientId, $revision]);
		$provider = $keyid !== '' ? Mail_Service_Ai::provider($this->db, $this->clientId, $keyid) : null;
		$result = $provider instanceof DEEC_Ai_Anthropic ? $provider->check() : 'key';
		if ($result === 'key') throw new DomainException('ADMIN_AI_KEY_UNAVAILABLE');
		if (!in_array($result, self::TESTS, true)) $result = 'invalid';
		$this->db->update('mailaiaccess', ['testresult' => $result], ['clientid = ?' => $this->clientId, 'revision = ?' => $revision, 'tested = ?' => $now]);
		$this->log('tested_' . $result);
		return $result;
	}

	/**
	 * Stores the reply guidelines as a new version on top of the version the form showed (Mail_Service_Suggest::saveGuideline()).
	 * @return string saved or unchanged
	 * @throws DomainException with a message key
	 */
	public function saveGuideline(int $version, string $text): string
	{
		$result = Mail_Service_Suggest::saveGuideline($this->db, $this->clientId, $this->userId, $version, $text);
		if ($result === 'saved') $this->log('guideline');
		return $result;
	}

	/**
	 * Switches the preparation of replies without a request (Mail_Service_Suggest::run(), prepare) on or off for the
	 * company; it works only in the mailboxes that switch it on too. On only while the access is active (and it behaves
	 * as off while the access is not); off ends the prepared suggestions still waiting. Logged like every change.
	 * @throws DomainException ADMIN_AI_AUTOSUGGEST_UNAVAILABLE, ADMIN_AI_STALE
	 */
	public function saveAutosuggest(int $revision, bool $on): void
	{
		$this->change($revision, function (?array $row) use ($on): array {
			if ((bool)($row['autosuggest'] ?? false) === $on) return [[], []];
			if ($on && !Mail_Service_Ai::access($this->db, $this->clientId)['active']) throw new DomainException('ADMIN_AI_AUTOSUGGEST_UNAVAILABLE');
			if (!$on) Mail_Service_Suggest::stop($this->db, $this->clientId);
			return [['autosuggest' => $on ? 1 : 0], [$on ? 'autosuggest_on' : 'autosuggest_off']];
		});
	}

	/** Releases checked attachment text for reply suggestions or ends the release (Mail_Service_AttachmentText::release()). */
	public function saveSources(int $revision, bool $attachments): bool
	{
		return Mail_Service_AttachmentText::release($this->db, $this->clientId, $this->userId, $revision, $attachments);
	}

	/** The tenant's company knowledge for the page (Mail_Service_Knowledge), managed by the same administrators. */
	public function knowledge(): Mail_Service_Knowledge
	{
		return new Mail_Service_Knowledge($this->db, $this->clientId, $this->userId);
	}

	/**
	 * Applies a change in one transaction on the locked own entry (created when missing) of the revision the form was
	 * built from. $change returns the values and the logged actions; nothing is written without an effective action.
	 */
	private function change(int $revision, callable $change): void
	{
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT enabled, dailylimit, credential, revision, autosuggest FROM mailaiaccess WHERE clientid = ? FOR UPDATE', [$this->clientId]) ?: null;
			if ((int)($row['revision'] ?? 0) !== $revision) throw new DomainException('ADMIN_AI_STALE');
			[$values, $actions] = $change($row);
			if ($actions) {
				$now = gmdate('Y-m-d H:i:s');
				$values += ['modified' => $now, 'modifiedby' => $this->userId];
				if ($row) $this->db->query('UPDATE mailaiaccess SET ' . implode(', ', array_map(fn(string $column) => $this->db->quoteIdentifier($column) . ' = ?', array_keys($values)))
					. ', revision = revision + 1 WHERE clientid = ?', [...array_values($values), $this->clientId]);
				else $this->db->insert('mailaiaccess', $values + ['clientid' => $this->clientId, 'created' => $now]);
				foreach ($actions as $action) $this->log($action);
			}
			$this->db->commit();
			Mail_Service_Ai::reset();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	// Shared mailboxes of the tenant need a new release with the first own entry; logged per mailbox like a manual change.
	private function switchOff(): void
	{
		$now = gmdate('Y-m-d H:i:s');
		foreach ($this->db->fetchCol("SELECT id FROM mailbox WHERE clientid = ? AND type = 'shared' AND aimode <> 'off'", [$this->clientId]) as $id) {
			$this->db->update('mailbox', ['aimode' => 'off', 'modified' => $now, 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => (int)$id]);
			$this->db->insert('mailboxlog', ['clientid' => $this->clientId, 'mailboxid' => (int)$id, 'action' => 'ai_off', 'userid' => null, 'actor' => $this->userId, 'created' => $now]);
		}
	}

	// Drops waiting, queued and running work (checks and reply suggestions) of the tenant and stops its checks of existing messages.
	private function discard(): void
	{
		$now = gmdate('Y-m-d H:i:s');
		$this->db->query("UPDATE mailaibulk SET state = 'stopped', finished = ?, finishedby = ? WHERE clientid = ? AND state = 'active'", [$now, $this->userId, $this->clientId]);
		$this->db->query("UPDATE mailai SET state = 'discarded', error = 'access', detail = NULL, finished = ? WHERE clientid = ? AND state IN ('queued', 'waiting', 'running')", [$now, $this->clientId]);
		$this->db->query("UPDATE mailsuggest SET state = 'discarded', finished = ? WHERE clientid = ? AND state IN ('queued', 'running')", [$now, $this->clientId]);
	}

	private function log(string $action): void
	{
		$this->db->insert('mailaiaccesslog', ['clientid' => $this->clientId, 'action' => $action, 'actor' => $this->userId, 'created' => gmdate('Y-m-d H:i:s')]);
	}
}
