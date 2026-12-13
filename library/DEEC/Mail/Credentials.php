<?php

// Protects stored IMAP passwords with an installation key kept outside the database (configs/mail-credentials.key).
// Ciphertexts are bound to tenant, mailbox and key version, so they cannot be moved to another mailbox.
final class DEEC_Mail_Credentials
{
	public const FILE = '/configs/mail-credentials.key';
	public const VERSION = 1;
	// Longest password in bytes whose ciphertext ('v1:' + base64 of 24-byte nonce, password and 16-byte tag) fits mailbox.credential (1024).
	public const MAX_PASSWORD = 725;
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

	// Identity of an authorized reuse of a stored sending password; any change invalidates the authorization.
	public static function fingerprint(array $parts): string
	{
		ksort($parts);
		return hash('sha256', json_encode(array_map(static fn($value) => is_string($value) ? strtolower(trim($value)) : $value, $parts), JSON_THROW_ON_ERROR));
	}

	/**
	 * Server, port, transport and exact account a sending password was entered for, bound to its owner ('user' id or
	 * 'client' id). Recorded whenever the password is saved; a later change of any part breaks the binding, so a
	 * stored sending password never follows a host or account changed without entering the password again.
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
			return $exception->getMessage() === 'MAIL_KEY_MISSING' && is_writable(dirname(BASE_PATH . self::FILE)) && !$db->fetchOne('SELECT 1 FROM mailbox WHERE credential IS NOT NULL LIMIT 1');
		}
	}

	public static function keyExists(): bool
	{
		$path = BASE_PATH . self::FILE;
		clearstatcache(true, $path);
		return is_file($path) && !is_link($path);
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
			if (!$create || !$db || $db->fetchOne('SELECT 1 FROM mailbox WHERE credential IS NOT NULL LIMIT 1')) throw new RuntimeException('MAIL_KEY_MISSING');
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
