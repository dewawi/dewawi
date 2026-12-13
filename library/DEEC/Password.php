<?php

class DEEC_Password
{
	public const MIN_LENGTH = 8;
	// Passphrases from password managers fit; bcrypt itself evaluates the first 72 bytes.
	public const MAX_BYTES = 1024;
	// The administrator password that installations shipped with before the installer asked for one.
	public const DEFAULTS = ['admin'];
	private const COMMON = ['password', 'passwort', 'kennwort', '12345678', '123456789', '1234567890', '87654321', '11111111',
		'qwertz12', 'qwertz123', 'qwerty12', 'qwerty123', 'abcd1234', 'admin123', 'admin1234', 'administrator', 'dewawi', 'dewawi123', 'letmein1'];

	/**
	 * Checks a login password against a stored hash with one bcrypt-cost operation in every case, so that
	 * unknown accounts, legacy hashes and wrong passwords take the same time. Legacy hashes are unsalted MD5
	 * from early releases; they only count as such in their exact format and are compared in constant time.
	 */
	public static function verify(string $password, ?string $hash): array
	{
		if ($hash !== null && preg_match('/^[a-f0-9]{32}$/D', $hash)) {
			$valid = hash_equals($hash, md5($password));
			// A valid legacy password is rehashed right away, which costs the same as the dummy hash.
			if (!$valid) self::dummy($password);
			return ['valid' => $valid, 'rehash' => $valid];
		}
		if ($hash === null || $hash === '' || password_get_info($hash)['algo'] === null) {
			self::dummy($password);
			return ['valid' => false, 'rehash' => false];
		}
		$valid = password_verify($password, $hash);
		return ['valid' => $valid, 'rehash' => $valid && password_needs_rehash($hash, PASSWORD_DEFAULT)];
	}

	private static function dummy(string $password): void
	{
		password_hash(str_replace("\0", '', $password), PASSWORD_DEFAULT);
	}

	public static function hash(string $password): string
	{
		return password_hash($password, PASSWORD_DEFAULT);
	}

	public static function isDefault(string $password): bool
	{
		return in_array($password, self::DEFAULTS, true);
	}

	/**
	 * Returns the message key why a new password cannot be used, or null. Passwords are taken exactly as
	 * entered: no trimming and no composition rules, only a minimum length and no known or personal values.
	 */
	public static function policyError(string $password, array $personal = []): ?string
	{
		if (strlen($password) > self::MAX_BYTES) return 'MESSAGES_PASSWORD_TOO_LONG';
		if (!preg_match('//u', $password) || str_contains($password, "\0")) return 'MESSAGES_PASSWORD_INVALID';
		if (mb_strlen($password, 'UTF-8') < self::MIN_LENGTH) return 'MESSAGES_PASSWORD_TOO_SHORT';
		$lower = mb_strtolower($password, 'UTF-8');
		if (self::isDefault($password) || in_array($lower, self::COMMON, true)) return 'MESSAGES_PASSWORD_COMMON';
		foreach ($personal as $value) {
			if (is_string($value) && trim($value) !== '' && $lower === mb_strtolower(trim($value), 'UTF-8')) return 'MESSAGES_PASSWORD_PERSONAL';
		}
		return null;
	}
}
