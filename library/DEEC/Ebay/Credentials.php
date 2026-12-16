<?php

// Credentials of an eBay account (ebayaccount): the SFTP upload password, the eBay token and the certificate ID. They are
// stored only encrypted with the installation key of DEEC_Mail_Credentials (purpose 'ebay') and bound to tenant, account
// and type; the SFTP password also to server, port and login, so it never follows changed server settings. Plaintext
// values of earlier versions are never used: they wait for the conversion (convert(), run inside the update maintenance
// by secure() or by the operator with application/cli/ebay-credentials.php), which clears a plaintext only together with
// a ciphertext that was opened and compared before. See docs/ebay-credentials.md.
final class DEEC_Ebay_Credentials
{
	// type => [plaintext column of earlier versions, encrypted column, longest secret in bytes whose ciphertext fits]
	public const TYPES = ['sftp' => ['ftptoken', 'ftpcredential', DEEC_Mail_Credentials::MAX_PASSWORD], 'token' => ['token', 'tokencredential', 49000],
		'cert' => ['certid', 'certcredential', DEEC_Mail_Credentials::MAX_PASSWORD]];
	// Stored secrets; never part of responses, sessions, logs or exports.
	public const SECRETS = ['ftptoken', 'ftpcredential', 'token', 'tokencredential', 'certid', 'certcredential'];
	public const LOCK = 'dewawi-ebay-credentials';
	public const MISSING = 'EBAY_CREDENTIAL_MISSING';
	public const CONVERSION = 'EBAY_CREDENTIAL_CONVERSION';
	public const REAUTHORIZE = 'EBAY_CREDENTIAL_REAUTHORIZE';
	public const UPDATE = 'EBAY_CREDENTIAL_UPDATE';
	public const UNAVAILABLE = 'EBAY_CREDENTIAL_UNAVAILABLE';
	public const DEFAULT_PORT = 22;
	private const COLUMNS = ['id', 'clientid', 'ftphost', 'ftpport', 'ftpusername', 'ftptoken', 'ftpcredential', 'ftphostkey', 'token', 'tokencredential', 'certid', 'certcredential', 'appid'];

	private Zend_Db_Adapter_Abstract $db;
	private ?array $columns = null;

	public function __construct(Zend_Db_Adapter_Abstract $db) { $this->db = $db; }

	/**
	 * Upload server as the upload connects to it: canonical host, port (22 when empty, 0 when invalid) and login.
	 * @return array{host: string, port: int, user: string, complete: bool}
	 */
	public static function server(array $row): array
	{
		$raw = trim((string)($row['ftphost'] ?? ''));
		$canonical = $raw === '' ? null : DEEC_Mail_NetworkPolicy::host($raw);
		$port = trim((string)($row['ftpport'] ?? ''));
		$port = $port === '' ? self::DEFAULT_PORT : (preg_match('/^[1-9][0-9]{0,4}$/D', $port) && (int)$port <= 65535 ? (int)$port : 0);
		$user = trim((string)($row['ftpusername'] ?? ''));
		return ['host' => $canonical ?? strtolower($raw), 'port' => $port, 'user' => $user, 'complete' => $canonical !== null && $port > 0 && $user !== ''];
	}

	/** Encrypts $secret of $type for the account and (SFTP) server settings of $row. */
	public static function seal(Zend_Db_Adapter_Abstract $db, string $type, array $row, #[\SensitiveParameter] string $secret): string
	{
		return DEEC_Mail_Credentials::seal($db, 'ebay', self::context($type, $row), $secret, self::type($type)[2]);
	}

	/**
	 * The secret of $type for $row as it is stored now. @throws DomainException MISSING, CONVERSION (plaintext awaiting the
	 * conversion), UPDATE (database update pending) or REAUTHORIZE (stored for other settings or changed);
	 * RuntimeException (MAIL_KEY_*) when the key cannot be used. A plaintext value is never returned.
	 */
	public static function secret(string $type, array $row): string
	{
		[$plain, $column] = self::type($type);
		$waiting = (string)($row[$plain] ?? '') !== '';
		if (!array_key_exists($column, $row)) throw new DomainException($waiting ? self::UPDATE : self::MISSING);
		$sealed = (string)($row[$column] ?? '');
		if ($sealed === '') throw new DomainException($waiting ? self::CONVERSION : self::MISSING);
		try { return DEEC_Mail_Credentials::open('ebay', self::context($type, $row), $sealed); }
		catch (InvalidArgumentException $exception) { throw new DomainException(self::REAUTHORIZE); }
		catch (RuntimeException $exception) {
			if ($exception->getMessage() === 'MAIL_CREDENTIAL_INVALID') throw new DomainException(self::REAUTHORIZE);
			throw $exception;
		}
	}

	/** none, ready, conversion, update, reauthorize or unavailable (key missing or unusable); never returns the secret. */
	public static function state(string $type, array $row): string
	{
		try { self::secret($type, $row); return 'ready'; }
		catch (DomainException $exception) {
			return [self::MISSING => 'none', self::CONVERSION => 'conversion', self::UPDATE => 'update'][$exception->getMessage()] ?? 'reauthorize';
		}
		catch (RuntimeException $exception) { return 'unavailable'; }
	}

	/** Whether the encrypted columns of migration 1.1.9-1.2.0/008 exist. */
	public function ready(): bool
	{
		return !array_diff(['ftpcredential', 'ftphostkey', 'tokencredential', 'certcredential'], $this->columns());
	}

	/**
	 * Read-only list of every stored secret of all accounts and tenants with a fingerprint of account, type and binding
	 * (never the secret). States: ready, reauthorize, unavailable (key), plaintext (awaiting conversion), inconsistent
	 * (plaintext beside a ciphertext) and owner (no valid tenant or account; never converted). The digest names exactly
	 * this inventory for convert().
	 */
	public function inventory(): array
	{
		$entries = [];
		foreach ($this->rows() as $row) foreach (self::TYPES as $type => [$plain, $column]) {
			$hasPlain = (string)($row[$plain] ?? '') !== '';
			$hasSealed = (string)($row[$column] ?? '') !== '';
			if (!$hasPlain && !$hasSealed) continue;
			$state = (int)$row['clientid'] < 1 ? 'owner' : ($hasPlain ? ($hasSealed ? 'inconsistent' : 'plaintext') : self::state($type, $row));
			$entries[] = ['id' => (int)$row['id'], 'tenant' => (int)$row['clientid'], 'type' => $type, 'state' => $state, 'fingerprint' => self::fingerprint($type, $row)];
		}
		$counts = array_count_values(array_column($entries, 'state'));
		ksort($counts);
		return ['schema' => $this->ready(), 'inventory_sha256' => hash('sha256', json_encode(array_map(static fn(array $entry): array => [$entry['fingerprint'], $entry['state']], $entries), JSON_THROW_ON_ERROR)),
			'counts' => $counts, 'plaintext' => count(array_filter($entries, static fn(array $entry): bool => in_array($entry['state'], ['plaintext', 'inconsistent'], true))), 'entries' => $entries];
	}

	/**
	 * Converts the inventory with digest $expected: each plaintext is encrypted for its current binding, the ciphertext
	 * is opened and compared, and only then are both written in one statement while the row is still unchanged. A
	 * plaintext beside a ciphertext is only removed when the ciphertext holds the same value. Each row is written on its
	 * own, so an interrupted run leaves every row either converted or unchanged and can simply run again.
	 */
	public function convert(string $expected): array
	{
		if (!$this->ready()) throw new RuntimeException('schema_missing');
		if (!DEEC_Mail_Credentials::ready($this->db)) throw new RuntimeException('key_unavailable');
		return $this->locked(function() use ($expected): array {
			$inventory = $this->inventory();
			if (!hash_equals($inventory['inventory_sha256'], $expected)) throw new RuntimeException('inventory_changed');
			$results = [];
			foreach ($inventory['entries'] as $entry) {
				if (!in_array($entry['state'], ['plaintext', 'inconsistent'], true)) continue;
				$results[] = ['id' => $entry['id'], 'type' => $entry['type'], 'fingerprint' => $entry['fingerprint'], 'result' => $this->convertEntry($entry)];
			}
			$counts = array_count_values(array_column($results, 'result'));
			ksort($counts);
			$after = $this->inventory();
			return ['results' => $results, 'counts' => $counts, 'plaintext_remaining' => $after['plaintext'], 'inventory_after' => $after['counts']];
		});
	}

	/**
	 * Readiness for the update release (DEEC_Mail_SmtpConversion::check); null before migration 008. Blocking:
	 * ebay_conversion (plaintext the automatic step converts or removes) and ebay_unavailable (the key cannot be used).
	 * Attention, keyed 'ebay:<fingerprint>:<state>': plaintext the conversion keeps for a decision, owner (no valid tenant
	 * or account), inconsistent (beside a different ciphertext) and too_long. Never returns a secret.
	 */
	public function readiness(): ?array
	{
		if (!$this->ready()) return null;
		$key = DEEC_Mail_Credentials::ready($this->db);
		$blocking = $attention = $states = [];
		foreach ($this->rows() as $row) foreach (self::TYPES as $type => [$plain, $column, $max]) {
			$value = (string)($row[$plain] ?? '');
			$sealed = (string)($row[$column] ?? '');
			if ($value === '') {
				if ($sealed !== '' && self::state($type, $row) === 'unavailable') $states[] = 'unavailable';
				continue;
			}
			if ((int)$row['clientid'] < 1) $state = 'owner';
			elseif ($sealed !== '') {
				$state = self::state($type, $row);
				// The conversion only drops a plaintext that the ciphertext holds as well.
				$state = $state === 'unavailable' ? $state : ($state === 'ready' && hash_equals(self::secret($type, $row), $value) ? 'conversion' : 'inconsistent');
			}
			else $state = strlen($value) > $max ? 'too_long' : ($key ? 'conversion' : 'unavailable');
			$states[] = $state;
			if (in_array($state, ['owner', 'inconsistent', 'too_long'], true)) $attention[] = 'ebay:' . self::fingerprint($type, $row) . ':' . $state;
		}
		foreach (['conversion', 'unavailable'] as $state) if (in_array($state, $states, true)) $blocking[] = 'ebay_' . $state;
		sort($attention);
		$counts = array_count_values($states);
		ksort($counts);
		return ['blocking' => $blocking, 'attention' => $attention, 'counts' => $counts];
	}

	/**
	 * Step of an update maintenance without an operator decision: converts the current inventory. A plaintext is bound to
	 * the settings it is stored with; no upload uses it before an administrator confirmed that server (DEEC_Ebay_Sftp).
	 */
	public function secure(): ?array
	{
		if (!$this->ready()) return null;
		$inventory = $this->inventory();
		if (!$inventory['plaintext'] || !DEEC_Mail_Credentials::ready($this->db)) return null;
		return $this->convert($inventory['inventory_sha256']);
	}

	/**
	 * Saves the upload server of account $id of tenant $clientId and, when given, a new SFTP password for exactly these
	 * settings; $password null keeps the stored one and $remove deletes it. A changed server or port drops the confirmed
	 * server key. A stored password is never bound to another server, port or login: those only change together with a
	 * new password or its removal. @throws DomainException with a message key
	 */
	public function saveServer(int $clientId, int $id, array $settings, #[\SensitiveParameter] ?string $password, bool $remove): void
	{
		if (!$this->ready()) throw new DomainException(self::UPDATE);
		$host = trim((string)($settings['ftphost'] ?? ''));
		$port = trim((string)($settings['ftpport'] ?? ''));
		$user = trim((string)($settings['ftpusername'] ?? ''));
		if ($host === '' || DEEC_Mail_NetworkPolicy::host($host) === null) throw new DomainException('EBAY_SERVER_HOST_INVALID');
		if (self::server(['ftpport' => $port])['port'] === 0) throw new DomainException('EBAY_SERVER_PORT_INVALID');
		if ($user === '' || strlen($user) > 255 || preg_match('/[\x00-\x1f\x7f]/', $user)) throw new DomainException('EBAY_SERVER_USER_INVALID');
		if ($password === '') $password = null;
		if ($password !== null && (strlen($password) > self::TYPES['sftp'][2] || str_contains($password, "\0"))) throw new DomainException('EBAY_SERVER_PASSWORD_INVALID');
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT ' . $this->select() . ' FROM ebayaccount WHERE id = ? AND clientid = ? FOR UPDATE', [$id, $clientId]);
			if (!$row) throw new DomainException('MESSAGES_RECORD_UNAVAILABLE');
			$values = ['ftphost' => $host, 'ftpport' => $port === '' ? (string)self::DEFAULT_PORT : (string)(int)$port, 'ftpusername' => $user];
			$next = array_merge($row, $values);
			$before = self::server($row);
			$after = self::server($next);
			$moved = [$before['host'], $before['port'], $before['user']] !== [$after['host'], $after['port'], $after['user']];
			$stored = (string)($row['ftptoken'] ?? '') !== '' || (string)($row['ftpcredential'] ?? '') !== '';
			if ($moved && $stored && $password === null && !$remove) throw new DomainException('EBAY_SERVER_PASSWORD_REQUIRED');
			if ([$before['host'], $before['port']] !== [$after['host'], $after['port']]) $values['ftphostkey'] = null;
			if ($remove) $values += ['ftpcredential' => null, 'ftptoken' => null];
			elseif ($password !== null) {
				try { $sealed = self::seal($this->db, 'sftp', $next, $password); }
				catch (RuntimeException $exception) { throw new DomainException(self::UNAVAILABLE); }
				if (!hash_equals(DEEC_Mail_Credentials::open('ebay', self::context('sftp', $next), $sealed), $password)) throw new RuntimeException('verification_failed');
				$values += ['ftpcredential' => $sealed, 'ftptoken' => null];
			}
			$this->db->update('ebayaccount', $values, ['id = ?' => $id, 'clientid = ?' => $clientId]);
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	/**
	 * Records the server key an administrator confirmed (DEEC_Ebay_Sftp::trust()) for account $id, only while its server
	 * and port are still exactly those of $expected, the row the key was fetched for.
	 */
	public function trust(int $clientId, int $id, array $expected, string $value): bool
	{
		$where = [$this->db->quoteInto('id = ?', $id), $this->db->quoteInto('clientid = ?', $clientId)];
		foreach (['ftphost', 'ftpport'] as $column) {
			$where[] = ($expected[$column] ?? null) === null ? $column . ' IS NULL' : $this->db->quoteInto($column . ' = ?', (string)$expected[$column]);
		}
		// An unchanged value counts as no affected row in MariaDB.
		return $this->db->update('ebayaccount', ['ftphostkey' => $value], $where) === 1
			|| $this->db->fetchOne('SELECT ftphostkey FROM ebayaccount WHERE ' . implode(' AND ', $where)) === $value;
	}

	private function convertEntry(array $entry): string
	{
		[$plain, $column, $max] = self::type($entry['type']);
		return $this->rowLocked($entry['id'], function(array $row) use ($entry, $plain, $column, $max): string {
			if (self::fingerprint($entry['type'], $row) !== $entry['fingerprint']) return 'conflict';
			$value = (string)($row[$plain] ?? '');
			$sealed = (string)($row[$column] ?? '');
			if ($value === '') return 'conflict';
			if ($sealed !== '') {
				// A plaintext beside a ciphertext is only dropped when the ciphertext holds the same value.
				try { $opened = self::secret($entry['type'], $row); } catch (DomainException $exception) { $opened = null; }
				if ($opened === null || !hash_equals($opened, $value)) return 'inconsistent_kept';
				$this->db->update('ebayaccount', [$plain => null], ['id = ?' => (int)$row['id']]);
				return 'plaintext_removed';
			}
			if (strlen($value) > $max) return 'too_long';
			$sealed = self::seal($this->db, $entry['type'], $row, $value);
			if (!hash_equals(self::secret($entry['type'], [$column => $sealed] + $row), $value)) throw new RuntimeException('verification_failed');
			$this->db->update('ebayaccount', [$column => $sealed, $plain => null], ['id = ?' => (int)$row['id']]);
			$stored = $this->db->fetchRow('SELECT ' . $this->select() . ' FROM ebayaccount WHERE id = ?', [(int)$row['id']]);
			if (!$stored || (string)$stored[$column] !== $sealed || (string)($stored[$plain] ?? '') !== '') throw new RuntimeException('verification_failed');
			return 'converted';
		});
	}

	// Runs $action on row $id locked in its own transaction, only while every compared column is still as inventoried.
	private function rowLocked(int $id, callable $action): string
	{
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT ' . $this->select() . ' FROM ebayaccount WHERE id = ? FOR UPDATE', [$id]);
			$result = $row ? $action($row) : 'conflict';
			$this->db->commit();
			return $result;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	// Runs $action under the credential lock that serializes conversions.
	private function locked(callable $action)
	{
		if ((int)$this->db->fetchOne('SELECT GET_LOCK(?, 0)', [self::LOCK]) !== 1) throw new RuntimeException('busy');
		try { return $action(); }
		finally { $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK]); }
	}

	private function rows(): array
	{
		return $this->db->fetchAll('SELECT ' . $this->select() . ' FROM ebayaccount ORDER BY id');
	}

	private function select(): string
	{
		return implode(', ', array_map([$this->db, 'quoteIdentifier'], array_values(array_intersect(self::COLUMNS, $this->columns()))));
	}

	private function columns(): array
	{
		return $this->columns ??= array_map('strtolower', $this->db->fetchCol('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', ['ebayaccount']));
	}

	// Tenant, account and type; the SFTP password also its server, port and login, the certificate ID its application.
	private static function context(string $type, array $row): array
	{
		if ((int)($row['clientid'] ?? 0) < 1 || (int)($row['id'] ?? 0) < 1) throw new InvalidArgumentException('Invalid eBay credential owner');
		return self::binding($type, $row);
	}

	private static function binding(string $type, array $row): array
	{
		self::type($type);
		$context = ['ebayaccount', (int)($row['clientid'] ?? 0), (int)($row['id'] ?? 0), $type];
		if ($type === 'sftp') {
			$server = self::server($row);
			$context[] = [$server['host'], $server['port'], $server['user']];
		}
		if ($type === 'cert') $context[] = trim((string)($row['appid'] ?? ''));
		return $context;
	}

	// Identity of account, type and binding (never the secret) that the operator reviews and convert() expects.
	private static function fingerprint(string $type, array $row): string
	{
		return substr(hash('sha256', json_encode(self::binding($type, $row), JSON_THROW_ON_ERROR)), 0, 16);
	}

	private static function type(string $type): array
	{
		if (!isset(self::TYPES[$type])) throw new InvalidArgumentException('Invalid eBay credential type');
		return self::TYPES[$type];
	}
}
