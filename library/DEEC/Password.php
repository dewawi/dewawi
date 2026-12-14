<?php

class DEEC_Password
{
	// Single-factor login: NIST SP 800-63B-4 asks for at least 15 characters.
	public const MIN_LENGTH = 15;
	// Passphrases from password managers fit; longer input is refused before any hashing.
	public const MAX_BYTES = 1024;
	// The administrator password that installations shipped with before the installer asked for one.
	public const DEFAULTS = ['admin'];
	// bcrypt evaluates only the first 72 bytes of its input.
	private const BCRYPT_BYTES = 72;
	// Marks the format of hash(): bcrypt of the keyed digest of a password longer than 72 bytes; only that check applies.
	private const DIGEST_FORMAT = '$dewawi-sha384$';
	private const COMMON = ['password', 'passwort', 'kennwort', '12345678', '123456789', '1234567890', '87654321', '11111111',
		'qwertz12', 'qwertz123', 'qwerty12', 'qwerty123', 'abcd1234', 'admin123', 'admin1234', 'administrator', 'dewawi', 'dewawi123', 'letmein1',
		'administrator1', 'administrator12', 'administrator123', 'passwort1234567', 'password1234567', 'iloveyouiloveyou', 'dewawi123456789'];
	// Sequences whose parts are typical expected passwords, also read backwards.
	private const SEQUENCES = ['abcdefghijklmnopqrstuvwxyz', '012345678901234567890123456789', 'qwertzuiopüasdfghjklöäyxcvbnm', 'qwertzuiopasdfghjklyxcvbnm', 'qwertyuiopasdfghjklzxcvbnm',
		'1qay2wsx3edc4rfv5tgb6zhn7ujm8ik9ol0p', '1qaz2wsx3edc4rfv5tgb6yhn7ujm8ik9ol0p'];

	/**
	 * Checks a login password against a stored hash with the same hashing work in every case, so that unknown
	 * accounts, legacy hashes and wrong passwords take the same time. Legacy hashes are unsalted MD5 from early
	 * releases; they only count as such in their exact format and are compared in constant time. A marked digest hash
	 * (see hash()) is only checked as such. bcrypt hashes of passwords longer than 72 bytes stored before hash() reduced
	 * them only know the first 72 bytes: such a password stays valid but is never rehashed automatically, as that would
	 * bind the account to the variant just entered. Unmarked digest hashes of earlier development versions are marked
	 * at their next login.
	 */
	public static function verify(#[\SensitiveParameter] string $password, ?string $hash): array
	{
		if ($hash !== null && preg_match('/^[a-f0-9]{32}$/D', $hash)) {
			$valid = hash_equals($hash, md5($password));
			// A valid legacy password is rehashed right away, which costs the same as the dummy hash.
			if (!$valid) self::dummy($password);
			return ['valid' => $valid, 'rehash' => $valid];
		}
		if ($hash !== null && str_starts_with($hash, self::DIGEST_FORMAT)) {
			$inner = substr($hash, strlen(self::DIGEST_FORMAT));
			if (password_get_info($inner)['algo'] !== PASSWORD_BCRYPT) {
				self::dummy($password);
				return ['valid' => false, 'rehash' => false];
			}
			$valid = password_verify(self::digest($password), $inner);
			// A wrong long password costs as much as for any other account (see dummy()).
			if (!$valid && strlen($password) > self::BCRYPT_BYTES) password_verify($password, $inner);
			return ['valid' => $valid, 'rehash' => $valid && password_needs_rehash($inner, PASSWORD_DEFAULT)];
		}
		if ($hash === null || $hash === '' || password_get_info($hash)['algo'] === null) {
			self::dummy($password);
			return ['valid' => false, 'rehash' => false];
		}
		if (self::reduced($password, password_get_info($hash)['algo'])) {
			if (password_verify(self::digest($password), $hash)) return ['valid' => true, 'rehash' => true];
			return ['valid' => password_verify($password, $hash), 'rehash' => false];
		}
		$valid = password_verify($password, $hash);
		return ['valid' => $valid, 'rehash' => $valid && password_needs_rehash($hash, PASSWORD_DEFAULT)];
	}

	private static function dummy(#[\SensitiveParameter] string $password): void
	{
		$reduced = self::reduced($password, PASSWORD_DEFAULT);
		$hash = password_hash($reduced ? self::digest($password) : str_replace("\0", '', $password), PASSWORD_DEFAULT);
		// A long password costs two checks against a bcrypt hash (see verify()).
		if ($reduced) password_verify($password, $hash);
	}

	/**
	 * Hashes a new password completely: bcrypt input longer than 72 bytes is first reduced to a keyed digest, and that
	 * format is marked so that verify() never confuses it with a plain bcrypt hash.
	 */
	public static function hash(#[\SensitiveParameter] string $password): string
	{
		if (!self::reduced($password, PASSWORD_DEFAULT)) return password_hash($password, PASSWORD_DEFAULT);
		return self::DIGEST_FORMAT . password_hash(self::digest($password), PASSWORD_DEFAULT);
	}

	private static function reduced(#[\SensitiveParameter] string $password, ?string $algorithm): bool
	{
		return $algorithm === PASSWORD_BCRYPT && strlen($password) > self::BCRYPT_BYTES;
	}

	// 64 characters, which bcrypt evaluates completely.
	private static function digest(#[\SensitiveParameter] string $password): string
	{
		return base64_encode(hash_hmac('sha384', $password, 'dewawi-password-bcrypt', true));
	}

	public static function isDefault(#[\SensitiveParameter] string $password): bool
	{
		return in_array($password, self::DEFAULTS, true);
	}

	/**
	 * Returns the message key why a new password cannot be used, or null. Passwords are taken exactly as
	 * entered: no trimming and no composition rules, only a minimum length and no known, expected or personal values.
	 */
	public static function policyError(#[\SensitiveParameter] string $password, array $personal = []): ?string
	{
		if (strlen($password) > self::MAX_BYTES) return 'MESSAGES_PASSWORD_TOO_LONG';
		if (!preg_match('//u', $password) || str_contains($password, "\0")) return 'MESSAGES_PASSWORD_INVALID';
		if (mb_strlen($password, 'UTF-8') < self::MIN_LENGTH) return 'MESSAGES_PASSWORD_TOO_SHORT';
		$lower = mb_strtolower($password, 'UTF-8');
		$personal = array_filter(array_map(static fn($value) => is_string($value) ? mb_strtolower(trim($value), 'UTF-8') : '', $personal), 'strlen');
		if (in_array($lower, $personal, true)) return 'MESSAGES_PASSWORD_PERSONAL';
		if (self::isDefault($password) || in_array($lower, self::COMMON, true) || self::expected($lower, $personal)) return 'MESSAGES_PASSWORD_COMMON';
		return null;
	}

	// Repetitions of a short or known part ("aaaa…", "adminadmin…") and parts of keyboard, letter and digit sequences.
	private static function expected(#[\SensitiveParameter] string $lower, array $personal): bool
	{
		$compact = str_replace(' ', '', $lower);
		foreach (self::SEQUENCES as $sequence) {
			if (str_contains($sequence, $compact) || str_contains(implode('', array_reverse(mb_str_split($sequence, 1, 'UTF-8'))), $compact)) return true;
		}
		$length = mb_strlen($compact, 'UTF-8');
		for ($size = 1; $size <= intdiv($length, 2); $size++) {
			if ($length % $size !== 0) continue;
			$unit = mb_substr($compact, 0, $size, 'UTF-8');
			if (str_repeat($unit, intdiv($length, $size)) === $compact
				&& ($size < 8 || in_array($unit, self::COMMON, true) || in_array($unit, $personal, true) || in_array($unit, self::DEFAULTS, true))) return true;
		}
		return false;
	}
}
