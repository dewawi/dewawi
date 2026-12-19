<?php

// Protects stored passwords with an installation key kept outside the database (configs/mail-credentials.key), using
// libsodium XChaCha20-Poly1305 with a random nonce. IMAP passwords (format v1) are bound to tenant, mailbox and key
// version. Other secrets (format v2, see seal()) use a key derived per purpose and are bound to a caller context, so a
// ciphertext can neither be read for another purpose nor moved to another owner, tenant or endpoint. Besides mail, the
// eBay upload credentials (purpose 'ebay', DEEC_Ebay_Credentials), the own AI access of a tenant (purpose 'anthropic',
// Mail_Service_Ai) and the short-lived website preview tokens (purpose 'preview', DEEC_Site_Preview) use this key; there
// is no second key.
final class DEEC_Mail_Credentials
{
	public const FILE = '/configs/mail-credentials.key';
	public const VERSION = 1;
	// Longest password in bytes whose ciphertext ('v1:'/'v2:' + base64 of 24-byte nonce, password and 16-byte tag) fits
	// the 1024-character credential columns.
	public const MAX_PASSWORD = 725;
	// Purposes of v2 secrets and their key derivation ids; an id is never reused or renumbered.
	public const PURPOSES = ['smtp' => 1, 'ebay' => 2, 'anthropic' => 3, 'preview' => 4];
	// Encrypted columns per table: while any of them holds a value, a missing key is restored, never replaced.
	private const STORED = ['mailbox' => ['credential'], 'user' => ['smtpcredential'], 'config' => ['smtpcredential'], 'shop' => ['smtpcredential'],
		'ebayaccount' => ['ftpcredential', 'tokencredential', 'certcredential'], 'mailaiaccess' => ['credential']];
	// Tables whose encrypted columns exist only after a later update; before it they cannot hold a ciphertext.
	private const LATER = ['ebayaccount', 'mailaiaccess'];
	private const FORMAT = 2;
	private const KDF_CONTEXT = 'DWCRED02';
	private const HEADER = 'DEWAWI-MAIL-KEY-1 ';

	public static function available(): bool { return function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt'); }

	/** @return array{credential: string, credentialkey: int} */
	public static function encrypt(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId, string $password): array
	{
		if (!self::available()) throw new RuntimeException('MAIL_CRYPTO_UNAVAILABLE');
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($password, self::context($clientId, $mailboxId), $nonce, self::key($db, true));
		return ['credential' => 'v' . self::VERSION . ':' . base64_encode($nonce . $cipher), 'credentialkey' => self::VERSION];
	}

	public static function decrypt(int $clientId, int $mailboxId, string $credential, int $version): string
	{
		if (!self::available()) throw new RuntimeException('MAIL_CRYPTO_UNAVAILABLE');
		if ($version !== self::VERSION || !str_starts_with($credential, 'v' . self::VERSION . ':')) throw new RuntimeException('MAIL_CREDENTIAL_INVALID');
		$raw = base64_decode(substr($credential, 3), true);
		$size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ($raw === false || strlen($raw) <= $size) throw new RuntimeException('MAIL_CREDENTIAL_INVALID');
		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $size), self::context($clientId, $mailboxId), substr($raw, 0, $size), self::key(null, false));
		if ($plain === false) throw new RuntimeException('MAIL_CREDENTIAL_INVALID');
		return $plain;
	}

	/**
	 * Encrypts a secret for $purpose, bound to $context (e.g. owner and endpoint); the same context is needed to open it.
	 * $max: longest secret in bytes whose ciphertext fits the caller's column (MAX_PASSWORD for 1024 characters).
	 */
	public static function seal(Zend_Db_Adapter_Abstract $db, string $purpose, array $context, #[\SensitiveParameter] string $secret, int $max = self::MAX_PASSWORD): string
	{
		if (!self::available()) throw new RuntimeException('MAIL_CRYPTO_UNAVAILABLE');
		if ($secret === '' || strlen($secret) > $max) throw new LengthException('MAIL_CREDENTIAL_LENGTH');
		$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
		$cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($secret, self::associated($purpose, $context), $nonce, self::subkey($purpose, self::key($db, true)));
		return 'v' . self::FORMAT . ':' . base64_encode($nonce . $cipher);
	}

	/**
	 * Decrypts a secret of seal(). @throws RuntimeException MAIL_CREDENTIAL_INVALID when it was sealed for another purpose
	 * or context or was changed; MAIL_KEY_MISSING/MAIL_KEY_UNAVAILABLE when the key cannot be used.
	 */
	public static function open(string $purpose, array $context, string $sealed): string
	{
		if (!self::available()) throw new RuntimeException('MAIL_CRYPTO_UNAVAILABLE');
		$key = self::subkey($purpose, self::key(null, false));
		$raw = str_starts_with($sealed, 'v' . self::FORMAT . ':') ? base64_decode(substr($sealed, 3), true) : false;
		$size = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ($raw === false || strlen($raw) <= $size + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) throw new RuntimeException('MAIL_CREDENTIAL_INVALID');
		$plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw, $size), self::associated($purpose, $context), substr($raw, 0, $size), $key);
		if ($plain === false) throw new RuntimeException('MAIL_CREDENTIAL_INVALID');
		return $plain;
	}

	// Identity of an authorized reuse of a stored sending password; any change invalidates the authorization.
	public static function fingerprint(array $parts): string
	{
		ksort($parts);
		return hash('sha256', json_encode(array_map(static fn($value) => is_string($value) ? strtolower(trim($value)) : $value, $parts), JSON_THROW_ON_ERROR));
	}

	/**
	 * Unencrypted binding of migration 1.1.9-1.2.0/003 (server, port, transport and exact account a sending password was
	 * entered for, bound to its owner 'user' id or 'client' id). Only read when existing plaintext passwords are
	 * converted (DEEC_Mail_Smtp); encrypted passwords carry their binding in the ciphertext.
	 */
	public static function smtpBinding(string $scope, int $ownerId, array $smtp): string
	{
		return hash('sha256', json_encode([$scope, $ownerId, strtolower(trim((string)($smtp['smtphost'] ?? ''))), (int)($smtp['smtpport'] ?? 0),
			strtolower(trim((string)($smtp['smtpsecure'] ?? ''))), trim((string)($smtp['smtpuser'] ?? ''))], JSON_THROW_ON_ERROR));
	}

	/**
	 * Whether a password can be stored now: the key is usable, or it may still be created because no ciphertext exists.
	 * A missing key with existing ciphertexts must be restored from the backup; it is never replaced silently.
	 */
	public static function ready(Zend_Db_Adapter_Abstract $db): bool
	{
		if (!self::available()) return false;
		try { self::key(null, false); return true; }
		catch (RuntimeException $exception) {
			return $exception->getMessage() === 'MAIL_KEY_MISSING' && is_writable(dirname(BASE_PATH . self::FILE)) && !self::stored($db);
		}
	}

	public static function keyExists(): bool
	{
		$path = BASE_PATH . self::FILE;
		clearstatcache(true, $path);
		return is_file($path) && !is_link($path);
	}

	/**
	 * Whether any encrypted secret exists (mail, eBay or AI access): then a missing key must be restored, never replaced. Columns of
	 * LATER tables count once their update created them; the mail columns are required, so a failed check never reads
	 * as "nothing stored".
	 */
	public static function stored(Zend_Db_Adapter_Abstract $db): bool
	{
		$existing = [];
		foreach ($db->fetchAll('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . implode(', ', array_map([$db, 'quote'], self::LATER)) . ')') as $column) {
			$existing[strtolower($column['TABLE_NAME'])][] = strtolower($column['COLUMN_NAME']);
		}
		$checks = [];
		foreach (self::STORED as $table => $columns) {
			if (in_array($table, self::LATER, true)) $columns = array_intersect($columns, $existing[$table] ?? []);
			if (!$columns) continue;
			$checks[] = 'EXISTS(SELECT 1 FROM ' . $db->quoteIdentifier($table) . ' WHERE ' . implode(' OR ', array_map(static fn(string $column): string => $db->quoteIdentifier($column) . ' IS NOT NULL', $columns)) . ')';
		}
		return (bool)$db->fetchOne('SELECT ' . implode(' OR ', $checks));
	}

	private static function associated(string $purpose, array $context): string
	{
		if (!isset(self::PURPOSES[$purpose])) throw new InvalidArgumentException('Invalid credential purpose');
		return json_encode(['dewawi-credential', self::FORMAT, $purpose, $context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	// Separate key per purpose, so ciphertexts of one purpose never open under another.
	private static function subkey(string $purpose, string $key): string
	{
		if (!isset(self::PURPOSES[$purpose])) throw new InvalidArgumentException('Invalid credential purpose');
		return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::PURPOSES[$purpose], self::KDF_CONTEXT, $key);
	}

	private static function context(int $clientId, int $mailboxId): string
	{
		if ($clientId < 1 || $mailboxId < 1) throw new InvalidArgumentException('Invalid credential context');
		return "dewawi-mail-imap\0" . $clientId . "\0" . $mailboxId . "\0" . self::VERSION;
	}

	private static function key(?Zend_Db_Adapter_Abstract $db, bool $create): string
	{
		$path = BASE_PATH . self::FILE;
		$directory = dirname($path);
		if (is_link($directory) || !is_dir($directory)) throw new RuntimeException('MAIL_KEY_UNAVAILABLE');
		clearstatcache(true, $path);
		if (!file_exists($path) && !is_link($path)) {
			// A new key would make every stored password unreadable; it is only created for the very first one.
			if (!$create || !$db || self::stored($db)) throw new RuntimeException('MAIL_KEY_MISSING');
			self::create($path);
		}
		if (is_link($path) || !is_file($path)) throw new RuntimeException('MAIL_KEY_UNAVAILABLE');
		$content = @file_get_contents($path);
		$key = is_string($content) && str_starts_with($content, self::HEADER) ? base64_decode(trim(substr($content, strlen(self::HEADER))), true) : false;
		if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) throw new RuntimeException('MAIL_KEY_UNAVAILABLE');
		return $key;
	}

	private static function create(string $path): void
	{
		$temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$previous = umask(0077);
		try {
			$handle = @fopen($temporary, 'xb');
			if (!$handle) throw new RuntimeException('MAIL_KEY_UNAVAILABLE');
			$content = self::HEADER . base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES)) . "\n";
			$ok = fwrite($handle, $content) === strlen($content) && fflush($handle) && (!function_exists('fsync') || fsync($handle));
			fclose($handle);
			if (!$ok || !chmod($temporary, 0600)) throw new RuntimeException('MAIL_KEY_UNAVAILABLE');
			// link() fails instead of replacing a key that a parallel request created first.
			if (!@link($temporary, $path) && !(is_file($path) && !is_link($path))) throw new RuntimeException('MAIL_KEY_UNAVAILABLE');
		} finally {
			@unlink($temporary);
			umask($previous);
		}
	}
}
