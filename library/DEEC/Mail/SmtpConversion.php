<?php

// One-time conversion of stored plaintext SMTP passwords into encrypted credentials (DEEC_Mail_Smtp), run only by the
// operator through application/cli/smtp-credentials.php. The inventory is read-only and lists every stored password
// with a fingerprint of its owner and endpoint but never the password. The conversion only runs for exactly the
// reviewed inventory (its digest), changes each row in one statement that also checks the row is still unchanged, and
// clears the plaintext only together with a ciphertext that was opened and compared before. A password keeps working
// for its endpoint when an existing binding of migration 003 confirms it or the operator approved its fingerprint;
// every other one is encrypted for its owner only and works again after it was entered again or approved later.
final class DEEC_Mail_SmtpConversion
{
	private const SOURCES = ['user' => 'user', 'client' => 'config', 'shop' => 'shop'];
	private const COLUMNS = ['id', 'clientid', 'smtphost', 'smtpport', 'smtpauth', 'smtpsecure', 'smtpuser', 'smtppass', 'smtpbinding', 'smtpcredential'];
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
			$after = $this->inventory();
			$counts = array_count_values(array_column($results, 'result'));
			ksort($counts);
			return ['results' => $results, 'counts' => $counts, 'plaintext_remaining' => $after['plaintext'], 'inventory_after' => $after['counts']];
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

	// Applies $values only while every credential column still holds what was read: a parallel save wins.
	private function update(string $source, array $row, array $values): bool
	{
		$table = self::SOURCES[$source];
		$where = ['id = ' . (int)$row['id'], 'clientid = ' . (int)$row['clientid']];
		foreach (['smtppass', 'smtpcredential', 'smtpbinding', 'smtphost', 'smtpuser', 'smtpport', 'smtpsecure', 'smtpauth'] as $column) {
			if (!in_array($column, $this->columns($table), true)) continue;
			$name = $this->db->quoteIdentifier($column);
			// Exact comparison: a change of letter case is a change as well.
			$where[] = ($row[$column] ?? null) === null ? $name . ' IS NULL' : $this->db->quoteInto('BINARY ' . $name . ' = BINARY ?', (string)$row[$column]);
		}
		return $this->db->update($table, $values, $where) === 1;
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

	private function row(string $source, int $id): ?array
	{
		if (!isset(self::SOURCES[$source])) throw new InvalidArgumentException('Invalid SMTP credential source');
		$table = self::SOURCES[$source];
		$columns = array_values(array_intersect(self::COLUMNS, $this->columns($table)));
		$row = $this->db->fetchRow('SELECT ' . implode(', ', array_map([$this->db, 'quoteIdentifier'], $columns)) . ' FROM ' . $this->db->quoteIdentifier($table) . ' WHERE id = ?', [$id]);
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
