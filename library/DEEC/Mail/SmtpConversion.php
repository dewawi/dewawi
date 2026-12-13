<?php

// One-time conversion of stored plaintext SMTP passwords into encrypted credentials (DEEC_Mail_Smtp), run only by the
// operator through application/cli/smtp-credentials.php. The inventory is read-only and lists every stored password
// with a fingerprint of its owner and endpoint but never the password. The conversion only runs for exactly the
// reviewed inventory (its digest), changes each row only while it is locked and still unchanged, and clears the
// plaintext only together with a ciphertext that was opened and compared before. The conversion runs only inside the
// update maintenance (see the tool), so no request, sign-in, send or worker runs meanwhile. A password keeps working
// for its endpoint when an existing binding of migration 003 confirms it or the operator approved its fingerprint;
// every other one is encrypted for its owner only and works again after it was entered again or approved later.
final class DEEC_Mail_SmtpConversion
{
	private const SOURCES = ['user' => 'user', 'client' => 'config', 'shop' => 'shop'];
	private const COLUMNS = ['id', 'clientid', 'smtphost', 'smtpport', 'smtpauth', 'smtpsecure', 'smtpuser', 'smtppass', 'smtpbinding', 'smtpcredential',
		'activated', 'deleted', 'name', 'title'];
	// Values that must still be unchanged when a row is written.
	private const COMPARED = ['clientid', 'smtppass', 'smtpcredential', 'smtpbinding', 'smtphost', 'smtpuser', 'smtpport', 'smtpsecure', 'smtpauth'];
	// Sessions of earlier versions held the complete user row, including the sending password.
	private const SESSION_SECRET = '/s:(\d+):"(smtppass|smtpcredential|smtpbinding)";s:(\d+):"/';
	// Readiness states that block releasing normal operation, and those that need an explicit acceptance.
	public const BLOCKING = ['conversion', 'unavailable'];
	public const ATTENTION = ['approval', 'reauthorize', 'missing', 'incomplete', 'policy', 'inconsistent'];
	public const LOCK = 'dewawi-smtp-credentials';

	private Zend_Db_Adapter_Abstract $db;
	/** @var array<string, list<string>> */
	private array $columns = [];

	public function __construct(Zend_Db_Adapter_Abstract $db) { $this->db = $db; }

	/**
	 * Read-only list of stored passwords. States: ready (usable), pending (encrypted for its owner, awaiting approval),
	 * reauthorize (encrypted for other settings: must be entered again), unavailable (key unusable), bound (plaintext
	 * with a valid existing binding), review (plaintext, needs approval or is encrypted for its owner only), incomplete
	 * (plaintext without a complete login endpoint) and inconsistent (plaintext and ciphertext at the same time).
	 */
	public function inventory(bool $resolve = false): array
	{
		$entries = [];
		foreach (self::SOURCES as $source => $table) {
			foreach ($this->rows($source) as $row) {
				if (!DEEC_Mail_Smtp::stored($row)) continue;
				$endpoint = DEEC_Mail_Smtp::endpoint($source, $row);
				$entries[] = ['source' => $source, 'id' => (int)$row['id'], 'tenant' => (int)$row['clientid'], 'fingerprint' => self::fingerprint($source, $row),
					'state' => $this->state($source, $row), 'host' => $endpoint['host'] ?? '', 'port' => $endpoint['port'] ?? 0, 'secure' => $endpoint['secure'] ?? '',
					'user' => $endpoint['user'] ?? '', 'login' => (bool)($endpoint['auth'] ?? false), 'policy' => self::policy($endpoint, $resolve)];
			}
		}
		$counts = array_count_values(array_column($entries, 'state'));
		ksort($counts);
		return ['schema' => $this->ready(), 'inventory_sha256' => self::digest($entries), 'counts' => $counts,
			'plaintext' => count(array_filter($entries, static fn($entry) => in_array($entry['state'], ['bound', 'review', 'incomplete', 'inconsistent'], true))),
			'unused_plaintext' => $this->unused(), 'entries' => $entries];
	}

	/**
	 * Converts the inventory with digest $expected. $approved: fingerprints the operator checked (server, port, transport
	 * and account belong to the owner); only entries in review or pending with a complete login endpoint qualify.
	 */
	public function convert(string $expected, array $approved): array
	{
		if (!$this->ready()) throw new RuntimeException('schema_missing');
		if (!DEEC_Mail_Credentials::ready($this->db)) throw new RuntimeException('key_unavailable');
		if ((int)$this->db->fetchOne('SELECT GET_LOCK(?, 0)', [self::LOCK]) !== 1) throw new RuntimeException('busy');
		try {
			$inventory = $this->inventory();
			if (!hash_equals($inventory['inventory_sha256'], $expected)) throw new RuntimeException('inventory_changed');
			$approved = array_fill_keys(array_map('strval', $approved), true);
			$eligible = [];
			foreach ($inventory['entries'] as $entry) {
				if (isset($approved[$entry['fingerprint']]) && in_array($entry['state'], ['review', 'pending'], true) && self::loginEndpoint($entry)) $eligible[$entry['fingerprint']] = true;
			}
			if ($unknown = array_diff_key($approved, $eligible)) throw new RuntimeException('approval_invalid:' . implode(',', array_keys($unknown)));
			$results = [];
			foreach ($inventory['entries'] as $entry) {
				$result = $this->convertEntry($entry, isset($approved[$entry['fingerprint']]));
				if ($result) $results[] = ['source' => $entry['source'], 'id' => $entry['id'], 'fingerprint' => $entry['fingerprint'], 'result' => $result];
			}
			$sessions = $this->cleanSessions();
			$after = $this->inventory();
			$counts = array_count_values(array_column($results, 'result'));
			ksort($counts);
			$readiness = $this->readiness();
			return ['results' => $results, 'counts' => $counts, 'plaintext_remaining' => $after['plaintext'], 'inventory_after' => $after['counts'], 'sessions' => $sessions,
				'readiness' => array_intersect_key($readiness, array_flip(['status', 'blocking', 'attention', 'digest', 'counts']))];
		} finally {
			$this->db->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK]);
		}
	}

	/** Stores a new password for a shop (shops have no password field in the interface). */
	public function store(string $source, int $id, string $password): string
	{
		if (!$this->ready()) throw new RuntimeException('schema_missing');
		$row = $this->row($source, $id);
		if (!$row) throw new RuntimeException('not_found');
		$values = DEEC_Mail_Smtp::values($this->db, $source, $row, ['smtppass' => $password]);
		$this->update($source, $row, $values);
		return DEEC_Mail_Smtp::state($source, $this->row($source, $id));
	}

	public function ready(): bool
	{
		foreach (self::SOURCES as $table) if (!in_array('smtpcredential', $this->columns($table), true)) return false;
		return true;
	}

	/**
	 * Whether sending can be released after an update, from the stored settings only (a technical check, never proof of
	 * delivery). Lists every configured account as required by the actual sending code (active users and shops with a
	 * server; the tenant settings of an existing tenant with a server, used by campaigns) or unused. States: ready,
	 * relay (sending without login), unused; blocking: conversion (plaintext awaiting conversion), unavailable (key);
	 * attention: approval (encrypted for its owner, awaiting approval), reauthorize, missing, incomplete (server
	 * settings), policy (server refused by the network policy), inconsistent (plaintext kept beside a ciphertext).
	 * Sessions still holding a password block; unused plaintext of the portal table and sessions that could not be
	 * checked need attention. 'attention' lists keys that an explicit release accepts.
	 */
	public function readiness(bool $resolve = false): array
	{
		$blocking = $attention = $accounts = [];
		if (!$this->ready()) $blocking[] = 'schema_missing';
		else {
			$companies = $this->db->fetchPairs('SELECT id, company FROM client WHERE deleted = 0');
			foreach (self::SOURCES as $source => $table) foreach ($this->rows($source) as $row) {
				$endpoint = DEEC_Mail_Smtp::endpoint($source, $row);
				if (!$endpoint && !DEEC_Mail_Smtp::stored($row)) continue;
				$required = $endpoint && $endpoint['host'] !== '' && ($source === 'client' ? isset($companies[$row['clientid']])
					: (int)($row['activated'] ?? 0) === 1 && (int)($row['deleted'] ?? 0) === 0);
				$state = $this->readyState($source, $row, $endpoint, $required, $resolve);
				$fingerprint = self::fingerprint($source, $row);
				$accounts[] = ['source' => $source, 'id' => (int)$row['id'], 'tenant' => (int)$row['clientid'], 'name' => (string)($source === 'client' ? ($companies[$row['clientid']] ?? '') : ($row['title'] ?? $row['name'] ?? '')),
					'fingerprint' => $fingerprint, 'required' => $required, 'state' => $state, 'host' => $endpoint['host'] ?? '', 'port' => $endpoint['port'] ?? 0, 'user' => $endpoint['user'] ?? ''];
				if (in_array($state, self::BLOCKING, true)) $blocking[] = $state;
				if (in_array($state, self::ATTENTION, true)) $attention[] = $fingerprint . ':' . $state;
			}
		}
		$sessions = $this->sessions();
		if ($sessions['secrets']) $blocking[] = 'sessions';
		if ($sessions['unreadable']) $attention[] = 'sessions:unreadable';
		if ($portal = $this->unused()) $attention[] = 'portal:' . $portal;
		$blocking = array_values(array_unique($blocking));
		sort($attention);
		$counts = array_count_values(array_column($accounts, 'state'));
		ksort($counts);
		return ['status' => $blocking ? 'blocked' : ($attention ? 'attention' : 'ready'), 'blocking' => $blocking, 'attention' => $attention,
			'digest' => hash('sha256', json_encode([$blocking, $attention], JSON_THROW_ON_ERROR)), 'counts' => $counts, 'sessions' => $sessions,
			'unused_plaintext' => $portal ?? 0, 'accounts' => $accounts];
	}

	/** Readiness for the update pages and release; null before migration 004. A failed check counts as blocking. */
	public static function check(Zend_Db_Adapter_Abstract $db): ?array
	{
		try {
			$conversion = new self($db);
			return $conversion->ready() ? $conversion->readiness() : null;
		} catch (Throwable $exception) {
			return ['status' => 'blocked', 'blocking' => ['verification'], 'attention' => [], 'digest' => '', 'counts' => [], 'sessions' => ['secrets' => 0, 'unreadable' => 0], 'unused_plaintext' => 0, 'accounts' => []];
		}
	}

	/**
	 * Release of normal operation at the end of an update maintenance. Blocking states always refuse it (smtp_blocked).
	 * Attention keys not accepted by an earlier release ($accepted) need the explicit acceptance of exactly this
	 * readiness ($accept: its digest), else smtp_acceptance. Returns the acceptance to record, or null.
	 */
	public static function release(?array $readiness, array $accepted, ?string $accept): ?array
	{
		if ($readiness === null) return null;
		if ($readiness['blocking']) throw new RuntimeException('smtp_blocked');
		if (!array_diff($readiness['attention'], $accepted)) return null;
		if (!is_string($accept) || !hash_equals($readiness['digest'], $accept)) throw new RuntimeException('smtp_acceptance');
		return ['at' => time(), 'digest' => $readiness['digest'], 'attention' => $readiness['attention']];
	}

	/**
	 * Removes the SMTP secrets from sessions of earlier versions (they held the complete user row). Each value is replaced
	 * by null in place while the session file is locked like PHP itself does, so the user stays signed in; the next
	 * request reloads the account anyway. Returns counts of cleaned sessions and of those that could not be cleaned.
	 */
	public function cleanSessions(): array
	{
		$result = ['cleaned' => 0, 'failed' => 0];
		foreach ($this->sessionFiles() as $path) {
			$handle = @fopen($path, 'r+b');
			if (!$handle) { $result['failed']++; continue; }
			try {
				if (!flock($handle, LOCK_EX | LOCK_NB)) { $result['failed']++; continue; }
				$data = stream_get_contents($handle);
				$clean = is_string($data) ? self::withoutSecrets($data) : null;
				if ($clean === null) { $result['failed']++; continue; }
				if ($clean === $data) continue;
				if (!ftruncate($handle, 0) || !rewind($handle) || fwrite($handle, $clean) !== strlen($clean) || !fflush($handle)) { $result['failed']++; continue; }
				$result['cleaned']++;
			} finally {
				flock($handle, LOCK_UN);
				fclose($handle);
			}
		}
		return $result;
	}

	// Sessions with a stored SMTP secret, and session files that could not be read.
	private function sessions(): array
	{
		$result = ['secrets' => 0, 'unreadable' => 0];
		foreach ($this->sessionFiles() as $path) {
			$data = @file_get_contents($path);
			if (!is_string($data)) $result['unreadable']++;
			elseif (self::withoutSecrets($data) !== $data) $result['secrets']++;
		}
		return $result;
	}

	private function sessionFiles(): array
	{
		$directory = BASE_PATH . '/session';
		if (!is_dir($directory)) return [];
		return array_values(array_filter(glob($directory . '/sess_*') ?: [], static fn(string $path): bool => is_file($path) && !is_link($path)));
	}

	// The serialized session with each non-empty SMTP secret replaced by null; null when the data cannot be read safely.
	private static function withoutSecrets(string $data): ?string
	{
		$offset = 0;
		while (preg_match(self::SESSION_SECRET, $data, $match, PREG_OFFSET_CAPTURE, $offset)) {
			$start = $match[0][1];
			if ((int)$match[1][0] !== strlen($match[2][0])) { $offset = $start + 1; continue; }
			$length = (int)$match[3][0];
			$value = $start + strlen($match[0][0]);
			if (substr($data, $value + $length, 2) !== '";') return null;
			$name = 's:' . $match[1][0] . ':"' . $match[2][0] . '";';
			if ($length === 0) { $offset = $value + 2; continue; }
			$data = substr($data, 0, $start) . $name . 'N;' . substr($data, $value + $length + 2);
			$offset = $start + strlen($name) + 2;
		}
		return $data;
	}

	private function readyState(string $source, array $row, ?array $endpoint, bool $required, bool $resolve): string
	{
		$stored = DEEC_Mail_Smtp::stored($row) ? $this->state($source, $row) : 'none';
		if (in_array($stored, ['bound', 'review', 'incomplete'], true)) return 'conversion';
		if (in_array($stored, ['inconsistent', 'unavailable'], true)) return $stored;
		if (!$required) return 'unused';
		if (!$endpoint['auth']) return $endpoint['port'] > 0 ? 'relay' : 'incomplete';
		if ($endpoint['user'] === '' || $endpoint['port'] <= 0) return 'incomplete';
		if (self::policy($endpoint, $resolve) === 'blocked') return 'policy';
		if (!DEEC_Mail_Smtp::stored($row)) return 'missing';
		return ['ready' => 'ready', 'pending' => 'approval'][$stored] ?? 'reauthorize';
	}

	private function convertEntry(array $entry, bool $approved): ?string
	{
		$source = $entry['source'];
		$row = $this->row($source, $entry['id']);
		if (!$row || self::fingerprint($source, $row) !== $entry['fingerprint'] || $this->state($source, $row) !== $entry['state']) return 'conflict';
		$plain = (string)($row['smtppass'] ?? '');
		switch ($entry['state']) {
			case 'bound':
				return $this->seal($source, $row, $plain, true);
			case 'review':
			case 'incomplete':
				return $this->seal($source, $row, $plain, $approved);
			case 'pending':
				if (!$approved) return null;
				return $this->seal($source, $row, DEEC_Mail_Smtp::pending($source, $row), true);
			case 'inconsistent':
				// The plaintext is only dropped when the existing ciphertext holds the same password.
				if (!hash_equals($this->opened($source, $row) ?? "\0", $plain)) return 'inconsistent_kept';
				return $this->update($source, $row, ['smtppass' => null] + $this->bindingReset($source)) ? 'plaintext_removed' : 'conflict';
		}
		return null;
	}

	// Encrypts, proves that the ciphertext opens to the same password and replaces the plaintext in one statement.
	private function seal(string $source, array $row, string $password, bool $authorized): string
	{
		if (strlen($password) > DEEC_Mail_Credentials::MAX_PASSWORD) return 'too_long';
		$sealed = DEEC_Mail_Smtp::seal($this->db, $source, $row, $password, $authorized);
		$check = ['smtpcredential' => $sealed] + $row;
		$opened = $authorized ? DEEC_Mail_Smtp::password($source, $check) : DEEC_Mail_Smtp::pending($source, $check);
		if (!hash_equals($opened, $password)) throw new RuntimeException('verification_failed');
		if (!$this->update($source, $row, ['smtpcredential' => $sealed, 'smtppass' => null] + $this->bindingReset($source))) return 'conflict';
		$stored = $this->row($source, (int)$row['id']);
		if (!$stored || (string)$stored['smtpcredential'] !== $sealed || (string)($stored['smtppass'] ?? '') !== '') throw new RuntimeException('verification_failed');
		return $authorized ? 'authorized' : 'owner_only';
	}

	// Applies $values only while every credential and endpoint column still holds what was read: a parallel save wins.
	// The row is locked and compared here, so the old password never appears in a statement, query log or error.
	private function update(string $source, array $row, array $values): bool
	{
		$this->db->beginTransaction();
		try {
			$current = $this->row($source, (int)$row['id'], true);
			foreach (self::COMPARED as $column) {
				if (!$current || !array_key_exists($column, $current)) continue;
				$old = $row[$column] ?? null; $now = $current[$column];
				// Exact comparison: a change of letter case is a change as well.
				if ($old === null || $now === null ? $old !== $now : (string)$old !== (string)$now) $current = null;
			}
			if (!$current) { $this->db->rollBack(); return false; }
			$this->db->update(self::SOURCES[$source], $values, ['id = ?' => (int)$row['id']]);
			$this->db->commit();
			return true;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	private function bindingReset(string $source): array
	{
		return in_array('smtpbinding', $this->columns(self::SOURCES[$source]), true) ? ['smtpbinding' => null] : [];
	}

	private function state(string $source, array $row): string
	{
		$plain = (string)($row['smtppass'] ?? '') !== '';
		$sealed = (string)($row['smtpcredential'] ?? '') !== '';
		if ($plain && $sealed) return 'inconsistent';
		if ($sealed) {
			$state = DEEC_Mail_Smtp::state($source, $row);
			if ($state !== 'reauthorize') return $state;
			try { DEEC_Mail_Smtp::pending($source, $row); return 'pending'; } catch (RuntimeException $exception) { return 'reauthorize'; }
		}
		$endpoint = DEEC_Mail_Smtp::endpoint($source, $row);
		if (!$endpoint || !$endpoint['auth'] || $endpoint['host'] === '' || $endpoint['port'] <= 0 || $endpoint['user'] === '') return 'incomplete';
		return $this->bound($source, $row) ? 'bound' : 'review';
	}

	// The unencrypted binding of migration 003, as it was computed when the password was saved.
	private function bound(string $source, array $row): bool
	{
		$binding = (string)($row['smtpbinding'] ?? '');
		if ($binding === '' || $source === 'shop') return false;
		$owner = $source === 'user' ? (int)$row['id'] : (int)$row['clientid'];
		$fields = $source === 'user' ? ['smtpport' => 0] + $row : $row;
		return hash_equals(DEEC_Mail_Credentials::smtpBinding($source, $owner, $fields), $binding);
	}

	private function opened(string $source, array $row): ?string
	{
		try { return DEEC_Mail_Smtp::password($source, $row); } catch (DomainException | RuntimeException $exception) {}
		try { return DEEC_Mail_Smtp::pending($source, $row); } catch (RuntimeException $exception) { return null; }
	}

	private function rows(string $source): array
	{
		$table = self::SOURCES[$source];
		$columns = array_values(array_intersect(self::COLUMNS, $this->columns($table)));
		if (!in_array('smtppass', $columns, true)) return [];
		return $this->db->fetchAll('SELECT ' . implode(', ', array_map([$this->db, 'quoteIdentifier'], $columns)) . ' FROM ' . $this->db->quoteIdentifier($table) . ' ORDER BY id');
	}

	private function row(string $source, int $id, bool $lock = false): ?array
	{
		if (!isset(self::SOURCES[$source])) throw new InvalidArgumentException('Invalid SMTP credential source');
		$table = self::SOURCES[$source];
		$columns = array_values(array_intersect(self::COLUMNS, $this->columns($table)));
		$row = $this->db->fetchRow('SELECT ' . implode(', ', array_map([$this->db, 'quoteIdentifier'], $columns)) . ' FROM ' . $this->db->quoteIdentifier($table) . ' WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
		return $row ?: null;
	}

	private function columns(string $table): array
	{
		return $this->columns[$table] ??= array_map('strtolower', $this->db->fetchCol('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]));
	}

	// Plaintext SMTP passwords in tables no code reads (portal); reported for a separate decision, never changed here.
	private function unused(): int
	{
		if (!in_array('smtppass', $this->columns('portal'), true)) return 0;
		return (int)$this->db->fetchOne("SELECT COUNT(*) FROM portal WHERE smtppass IS NOT NULL AND smtppass <> ''");
	}

	private static function loginEndpoint(array $entry): bool
	{
		return $entry['login'] && $entry['host'] !== '' && $entry['port'] > 0 && $entry['user'] !== '';
	}

	// Identity of owner and endpoint (never the password); the operator approves exactly this.
	private static function fingerprint(string $source, array $row): string
	{
		$endpoint = DEEC_Mail_Smtp::endpoint($source, $row);
		$host = $endpoint ? (DEEC_Mail_NetworkPolicy::host($endpoint['host']) ?? strtolower($endpoint['host'])) : '';
		return substr(hash('sha256', json_encode([$source, (int)$row['id'], (int)$row['clientid'], $host, $endpoint['port'] ?? 0, $endpoint['secure'] ?? '',
			$endpoint['user'] ?? '', (bool)($endpoint['auth'] ?? false)], JSON_THROW_ON_ERROR)), 0, 16);
	}

	private static function digest(array $entries): string
	{
		return hash('sha256', json_encode(array_map(static fn($entry) => [$entry['fingerprint'], $entry['state']], $entries), JSON_THROW_ON_ERROR));
	}

	private static function policy(?array $endpoint, bool $resolve): string
	{
		if (!$endpoint || !$endpoint['auth'] || $endpoint['host'] === '' || $endpoint['port'] <= 0) return 'none';
		if (!DEEC_Mail_NetworkPolicy::host($endpoint['host']) || !in_array($endpoint['port'], DEEC_Mail_NetworkPolicy::settings()['smtpports'], true)) return 'blocked';
		if (!$resolve) return 'unchecked';
		try { DEEC_Mail_NetworkPolicy::target($endpoint['host'], $endpoint['port'], 'smtp'); return 'allowed'; }
		catch (DEEC_Mail_ImapException $exception) { return $exception->getMessage() === 'policy' ? 'blocked' : 'unresolved'; }
	}
}
