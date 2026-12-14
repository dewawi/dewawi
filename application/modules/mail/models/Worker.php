<?php

// Heartbeat of the installation-wide mail worker, so the interface can tell when automatic retrieval is not running.
class Mail_Model_Worker
{
	// No start for 15 minutes: longer than a worker run (Mail_Service_Sync::RUNTIME) plus the gap of an older 5-minute
	// schedule, so long runs and existing 5-minute entries are never reported as stopped.
	public const STALE = 900;
	public const COMMAND = '* * * * * php %s/application/cli/mail-sync.php --mode=run';

	private Zend_Db_Adapter_Abstract $db;

	public function __construct(Zend_Db_Adapter_Abstract $db) { $this->db = $db; }

	public function beat(bool $finished = false): void
	{
		$now = gmdate('Y-m-d H:i:s');
		if ($finished) $this->db->update('mailworker', ['finished' => $now], ['id = ?' => 1]);
		else $this->db->query('INSERT INTO mailworker (id, started, finished) VALUES (1, ?, NULL) ON DUPLICATE KEY UPDATE started = VALUES(started), finished = NULL', [$now]);
	}

	/** @return string active, stale or missing */
	public function state(): string
	{
		$started = $this->db->fetchOne('SELECT started FROM mailworker WHERE id = 1');
		if (!$started) return 'missing';
		return strtotime($started . ' UTC') < time() - self::STALE ? 'stale' : 'active';
	}

	public function summary(): array
	{
		$row = $this->db->fetchRow('SELECT started, finished FROM mailworker WHERE id = 1') ?: ['started' => null, 'finished' => null];
		$counts = $this->db->fetchRow('SELECT SUM(syncenabled = 1 AND syncblocked = 0) AS enabled, SUM(syncenabled = 1 AND syncblocked = 1) AS blocked FROM mailbox WHERE deleted = 0 AND imaphost IS NOT NULL');
		return ['worker' => $this->state(), 'started' => $row['started'], 'finished' => $row['finished'], 'enabled' => (int)$counts['enabled'], 'blocked' => (int)$counts['blocked']];
	}

	/** Banner data: plain guidance for users, a hint for tenant administrators, the server command only for the system operator. */
	public function banner(bool $admin): array
	{
		$state = $this->state();
		return ['state' => $state, 'admin' => $admin, 'command' => $state !== 'active' && DEEC_SystemOperator::allowed() ? self::command() : null];
	}

	// Only the system operator sees the server path.
	public static function command(): string { return sprintf(self::COMMAND, rtrim(BASE_PATH, '/')); }
}
