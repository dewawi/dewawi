<?php

// SFTP upload of the eBay export files. The server must first prove the key an administrator confirmed for exactly its
// host and port (ebayaccount.ftphostkey); only then is the password sent. Unknown or changed keys are never accepted
// automatically, and a confirmation is not transferred to other server settings. phpseclib 3 (Composer runtime library
// in vendor/, installed with composer install --no-dev) is loaded only here; getServerPublicHostKey() verifies the server's signature
// over the key exchange, and the login runs on that same connection. See docs/ebay-credentials.md.
final class DEEC_Ebay_Sftp
{
	public const TIMEOUT = 15;
	public const LIBRARY = 'phpseclib3\Net\SFTP';
	// Reasons an upload or a key check did not happen; translated message keys.
	public const UNAVAILABLE = 'EBAY_SFTP_UNAVAILABLE';
	public const INCOMPLETE = 'EBAY_SFTP_INCOMPLETE';
	public const UNCONFIRMED = 'EBAY_HOSTKEY_UNCONFIRMED';
	public const CHANGED = 'EBAY_HOSTKEY_CHANGED';
	public const POLICY = 'EBAY_SFTP_POLICY';
	public const CONNECTION = 'EBAY_SFTP_CONNECTION';
	public const LOGIN = 'EBAY_SFTP_LOGIN';
	public const UPLOAD = 'EBAY_SFTP_UPLOAD';

	/**
	 * Type and SHA-256 fingerprint (as ssh-keygen -l shows it) of a public key line "<algorithm> <base64 key>" as
	 * phpseclib reports the server key; null when it is not a well-formed SSH public key.
	 * @return array{type: string, fingerprint: string}|null
	 */
	public static function fingerprint(string $key): ?array
	{
		$parts = explode(' ', trim($key));
		$blob = count($parts) >= 2 ? base64_decode($parts[1], true) : false;
		if (!is_string($blob) || strlen($blob) < 8) return null;
		$length = unpack('N', substr($blob, 0, 4))[1];
		$type = substr($blob, 4, $length);
		if ($length < 1 || $length > 64 || strlen($type) !== $length || !preg_match('/^[a-z0-9][a-z0-9@.-]*$/D', $type) || strlen($blob) <= 4 + $length) return null;
		return ['type' => $type, 'fingerprint' => 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=')];
	}

	/**
	 * The key confirmed for the current server and port of $row, or null when none is, also when it was confirmed for
	 * other settings. @return array{type: string, fingerprint: string}|null
	 */
	public static function trusted(array $row): ?array
	{
		$server = DEEC_Ebay_Credentials::server($row);
		if (!preg_match('/^(\S+) ([0-9]{1,5}) ([a-z0-9][a-z0-9@.-]*) (SHA256:[A-Za-z0-9+\/]{43})$/D', (string)($row['ftphostkey'] ?? ''), $match)
			|| $match[1] !== $server['host'] || (int)$match[2] !== $server['port'] || $server['host'] === '') return null;
		return ['type' => $match[3], 'fingerprint' => $match[4]];
	}

	/** Value of ftphostkey for $key confirmed for the current server and port of $row. */
	public static function trust(array $row, array $key): string
	{
		$server = DEEC_Ebay_Credentials::server($row);
		if ($server['host'] === '' || $server['port'] < 1 || !preg_match('/^[a-z0-9][a-z0-9@.-]*$/D', $key['type'] ?? '') || !preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/D', $key['fingerprint'] ?? '')) {
			throw new InvalidArgumentException('Invalid server key');
		}
		return $server['host'] . ' ' . $server['port'] . ' ' . $key['type'] . ' ' . $key['fingerprint'];
	}

	/**
	 * State of the upload server for the account list and the upload: unconfigured, incomplete, a credential state of
	 * DEEC_Ebay_Credentials::state() other than ready (none, conversion, update, reauthorize, unavailable), unconfirmed or
	 * ready. Never connects.
	 */
	public static function status(array $row): string
	{
		$server = DEEC_Ebay_Credentials::server($row);
		if ($server['host'] === '' && trim((string)($row['ftpusername'] ?? '')) === '' && DEEC_Ebay_Credentials::state('sftp', $row) === 'none') return 'unconfigured';
		if (!$server['complete']) return 'incomplete';
		$state = DEEC_Ebay_Credentials::state('sftp', $row);
		if ($state !== 'ready') return $state;
		return self::trusted($row) ? 'ready' : 'unconfirmed';
	}

	/** status() per account id. */
	public static function statuses(iterable $accounts): array
	{
		$statuses = [];
		foreach ($accounts as $account) $statuses[(int)$account['id']] = self::status($account instanceof Zend_Db_Table_Row_Abstract ? $account->toArray() : (array)$account);
		return $statuses;
	}

	/**
	 * Connects without credentials and returns the key the server proved for its signature over the key exchange, for
	 * the administrator to compare and confirm. Never sends a password. @throws DomainException with a message key
	 */
	public static function probe(array $row): array
	{
		$server = DEEC_Ebay_Credentials::server($row);
		if ($server['host'] === '' || DEEC_Mail_NetworkPolicy::host($server['host']) === null || $server['port'] < 1) throw new DomainException(self::INCOMPLETE);
		return self::session($server, static fn($sftp, array $key): array => $key);
	}

	/**
	 * Uploads $local to $remote. Checks the settings, the stored password and the confirmed key before connecting, and
	 * sends the password only after the server proved exactly that key. @throws DomainException with a message key
	 */
	public static function upload(array $row, string $local, string $remote): void
	{
		$server = DEEC_Ebay_Credentials::server($row);
		if (!$server['complete']) throw new DomainException(self::INCOMPLETE);
		$trusted = self::trusted($row);
		if (!$trusted) throw new DomainException(self::UNCONFIRMED);
		try { $password = DEEC_Ebay_Credentials::secret('sftp', $row); }
		catch (RuntimeException $exception) { throw new DomainException(DEEC_Ebay_Credentials::UNAVAILABLE); }
		self::session($server, static function($sftp, array $key) use ($trusted, $server, $password, $local, $remote): void {
			if (!hash_equals($trusted['fingerprint'], $key['fingerprint'])) throw new DomainException(self::CHANGED);
			if ($sftp->login($server['user'], $password) !== true) throw new DomainException(self::LOGIN);
			if ($sftp->put($remote, $local, \phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE) !== true) throw new DomainException(self::UPLOAD);
		});
	}

	/** The phpseclib SFTP class of vendor/, or null when the runtime libraries are missing (composer install --no-dev not run). */
	public static function library(): ?string
	{
		$autoload = BASE_PATH . '/vendor/autoload.php';
		if (!class_exists(self::LIBRARY, false) && is_file($autoload)) require_once $autoload;
		return class_exists(self::LIBRARY) ? self::LIBRARY : null;
	}

	// Address to connect to: every address of the name must be allowed by the network policy of the mail connections
	// (configs/mail.ini), and the checked address is used, so a later DNS answer cannot redirect the connection.
	private static function address(string $host): string
	{
		$addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : DEEC_Mail_NetworkPolicy::resolve($host);
		if (!$addresses) throw new DomainException(self::CONNECTION);
		foreach ($addresses as $ip) if (!DEEC_Mail_NetworkPolicy::allowed($ip)) throw new DomainException(self::POLICY);
		return str_contains($addresses[0], ':') ? '[' . $addresses[0] . ']' : $addresses[0];
	}

	// Opens a connection, reads the proved server key and runs $action; library warnings and exceptions become CONNECTION.
	private static function session(array $server, callable $action)
	{
		$class = self::library();
		if (!$class) throw new DomainException(self::UNAVAILABLE);
		set_error_handler(static function(): bool { throw new DomainException(self::CONNECTION); }, E_WARNING | E_NOTICE | E_USER_ERROR | E_USER_WARNING | E_USER_NOTICE);
		// After its own timeout phpseclib still waits for the server identification up to default_socket_timeout.
		$socketTimeout = ini_set('default_socket_timeout', (string) self::TIMEOUT);
		$sftp = null;
		try {
			$sftp = new $class(self::address($server['host']), $server['port'], self::TIMEOUT);
			$reported = $sftp->getServerPublicHostKey();
			$key = is_string($reported) ? self::fingerprint($reported) : null;
			if (!$key) throw new DomainException(self::CONNECTION);
			return $action($sftp, $key);
		} catch (DomainException $exception) {
			throw $exception;
		} catch (Throwable $exception) {
			throw new DomainException(self::CONNECTION);
		} finally {
			try { if ($sftp && method_exists($sftp, 'disconnect')) $sftp->disconnect(); } catch (Throwable $exception) {}
			if ($socketTimeout !== false) ini_set('default_socket_timeout', $socketTimeout);
			restore_error_handler();
		}
	}
}
