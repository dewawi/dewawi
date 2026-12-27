<?php

/**
 * Private files of the installation below files/ that are never served directly: written once and content-addressed,
 * read only while size and SHA-256 still match. The one write and read path of every module (mail originals, drafts,
 * outgoing messages, documents).
 *
 * The documents' own area files/library/ (data, not the source folder library/) is refused by the web server like the
 * other private areas (.htaccess, or the equivalent rules where it is ignored) and by the application. Whether a request
 * through the web server showed this on this installation is recorded by a protection check (probe(), judge()):
 * private files go there only once it is protected (protection()).
 */
final class DEEC_Storage
{
	// The step of write() that failed, as the code of RuntimeException STORAGE_UNAVAILABLE.
	public const PATH = 1;
	public const DIRECTORY = 2;
	public const WRITE = 3;
	public const LINK = 4;
	public const LIBRARY = 'files/library';
	private const VERDICT = 'files/library/protection.json';
	private const PROBES = 'files/library/probe';
	// A probe can be judged this long after it was written.
	private const PROBE = 900;

	/**
	 * Writes $raw to $relative (below the installation) once: an existing file must have the same SHA-256. The bytes go
	 * to a temporary file next to the target, are checked and linked into place, which never replaces a file a parallel
	 * write completed in the meantime. Returns true only when this call created the file.
	 * @throws RuntimeException STORAGE_UNAVAILABLE (code: the step, PATH, DIRECTORY, WRITE or LINK), STORAGE_CONFLICT
	 */
	public static function write(string $relative, string $raw, string $sha256): bool
	{
		$target = realpath(BASE_PATH) . '/' . $relative;
		try { DEEC_Emailattachment::checkPath($target); }
		catch (InvalidArgumentException $exception) { throw new RuntimeException('STORAGE_UNAVAILABLE', self::PATH, $exception); }
		if (file_exists($target) || is_link($target)) {
			if (is_link($target) || !is_file($target) || !hash_equals($sha256, (string)hash_file('sha256', $target))) throw new RuntimeException('STORAGE_CONFLICT');
			return false;
		}
		self::directory(dirname($target));
		$temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = @fopen($temporary, 'xb');
		if (!$handle) throw new RuntimeException('STORAGE_UNAVAILABLE', self::WRITE);
		try {
			if (fwrite($handle, $raw) !== strlen($raw) || !fflush($handle) || (function_exists('fsync') && !fsync($handle))) throw new RuntimeException('STORAGE_UNAVAILABLE', self::WRITE);
		} catch (Throwable $exception) { fclose($handle); @unlink($temporary); throw $exception; }
		fclose($handle);
		chmod($temporary, 0640);
		if (!hash_equals($sha256, (string)hash_file('sha256', $temporary))) { @unlink($temporary); throw new RuntimeException('STORAGE_UNAVAILABLE', self::WRITE); }
		$linked = @link($temporary, $target);
		@unlink($temporary);
		if ($linked) return true;
		if (is_file($target) && !is_link($target) && hash_equals($sha256, (string)hash_file('sha256', $target))) return false;
		throw new RuntimeException('STORAGE_UNAVAILABLE', self::LINK);
	}

	/** The content of a file write() wrote, only while size and SHA-256 still match. @throws RuntimeException STORAGE_UNREADABLE (404) */
	public static function read(string $relative, int $size, string $sha256): string
	{
		$path = realpath(BASE_PATH) . '/' . $relative;
		try { DEEC_Emailattachment::checkPath($path); }
		catch (InvalidArgumentException $exception) { throw new RuntimeException('STORAGE_UNREADABLE', 404, $exception); }
		$raw = is_file($path) && !is_link($path) ? file_get_contents($path) : false;
		if (!is_string($raw) || strlen($raw) !== $size || !hash_equals($sha256, hash('sha256', $raw))) throw new RuntimeException('STORAGE_UNREADABLE', 404);
		return $raw;
	}

	/**
	 * The file write() wrote, opened read-only for reading it in parts, only while it is the file checked: opened first,
	 * then compared with what lies at the path (the same device and inode, a regular file, no symbolic link), its size
	 * and the SHA-256 read through this handle; rewound. The caller closes it.
	 * @return resource
	 * @throws RuntimeException STORAGE_UNREADABLE (404)
	 */
	public static function open(string $relative, int $size, string $sha256)
	{
		$path = realpath(BASE_PATH) . '/' . $relative;
		try { DEEC_Emailattachment::checkPath($path); }
		catch (InvalidArgumentException $exception) { throw new RuntimeException('STORAGE_UNREADABLE', 404, $exception); }
		$handle = is_file($path) && !is_link($path) ? @fopen($path, 'rb') : false;
		if (!$handle) throw new RuntimeException('STORAGE_UNREADABLE', 404);
		$opened = fstat($handle);
		$there = @lstat($path);
		$hash = hash_init('sha256');
		if (!$opened || !$there || ($there['mode'] & 0170000) !== 0100000 || $opened['dev'] !== $there['dev'] || $opened['ino'] !== $there['ino'] || $opened['size'] !== $size
			|| hash_update_stream($hash, $handle) !== $size || !hash_equals($sha256, hash_final($hash)) || !rewind($handle)) {
			fclose($handle);
			throw new RuntimeException('STORAGE_UNREADABLE', 404);
		}
		return $handle;
	}

	/**
	 * What lies at $relative, read without trusting it: missing, ok, different (size or SHA-256 do not match) or invalid
	 * (no regular file, a symbolic link on the way, outside the installation). $hash false: the size only.
	 */
	public static function state(string $relative, int $size, string $sha256, bool $hash = true): string
	{
		$path = realpath(BASE_PATH) . '/' . $relative;
		try { DEEC_Emailattachment::checkPath($path); }
		catch (InvalidArgumentException $exception) { return 'invalid'; }
		if (!file_exists($path) && !is_link($path)) return 'missing';
		if (is_link($path) || !is_file($path)) return 'invalid';
		return filesize($path) === $size && (!$hash || hash_equals($sha256, (string)hash_file('sha256', $path))) ? 'ok' : 'different';
	}

	/** The place of a document's file in the tenant's part of the library, by its content: files/library/<tenant>/<ab>/<sha256>. */
	public static function library(int $clientId, string $sha256): string
	{
		if ($clientId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) throw new InvalidArgumentException('Invalid storage context');
		return self::LIBRARY . '/' . (new DEEC_Directory())->getShortUrl($clientId) . '/' . substr($sha256, 0, 2) . '/' . $sha256;
	}

	/**
	 * Whether the web server refuses files/library on this installation: protected, exposed (a request delivered it) or
	 * unchecked (never checked, or checked for another installation folder or another library folder, as after moving
	 * or restoring the files). @return array{state: string, checked: ?string}
	 */
	public static function protection(?string $root = null): array
	{
		$root = self::root($root);
		$verdict = is_file($root . '/' . self::VERDICT) && !is_link($root . '/' . self::VERDICT) ? json_decode((string)file_get_contents($root . '/' . self::VERDICT), true) : null;
		if (!is_array($verdict) || ($verdict['place'] ?? null) !== self::place($root) || !in_array($verdict['state'] ?? null, ['protected', 'exposed'], true)) return ['state' => 'unchecked', 'checked' => null];
		return ['state' => $verdict['state'], 'checked' => is_string($verdict['checked'] ?? null) ? $verdict['checked'] : null];
	}

	/**
	 * Writes a harmless probe below files/library for a protection check. The page then requests $paths (relative to the
	 * installation's address: the probe, other spellings of it, the listing of its folder, its thumbnail) through the web
	 * server and hands what came back to judge(). @return array{token: string, paths: string[]}
	 * @throws RuntimeException STORAGE_UNAVAILABLE when the probe cannot be written
	 */
	public static function probe(?string $root = null): array
	{
		$root = self::root($root);
		$token = bin2hex(random_bytes(16));
		$folder = $root . '/' . self::PROBES;
		foreach ([self::LIBRARY, self::PROBES] as $part) {
			$current = $root . '/' . $part;
			if (is_link($current) || (!is_dir($current) && !@mkdir($current, 0770) && !is_dir($current))) throw new RuntimeException('STORAGE_UNAVAILABLE', self::DIRECTORY);
		}
		foreach (glob($folder . '/*.txt') ?: [] as $old) if (is_file($old) && !is_link($old) && filemtime($old) < time() - self::PROBE) @unlink($old);
		if (@file_put_contents($folder . '/' . $token . '.txt', self::secret($token), LOCK_EX) === false) throw new RuntimeException('STORAGE_UNAVAILABLE', self::WRITE);
		return ['token' => $token, 'paths' => self::paths($token)];
	}

	/**
	 * Records the result of a protection check: protected only when no answer to the probe's requests holds its content and
	 * no listing its name, else exposed. Answers are what the web server sent back (at most the first kilobytes each); an unknown or
	 * expired probe records nothing. The probe is removed. @return string protected, exposed or unchecked
	 * @param string[] $answers
	 */
	public static function judge(string $token, array $answers, ?string $root = null): string
	{
		$root = self::root($root);
		if (!preg_match('/^[a-f0-9]{32}$/D', $token)) return 'unchecked';
		$probe = $root . '/' . self::PROBES . '/' . $token . '.txt';
		if (!is_file($probe) || is_link($probe) || filemtime($probe) < time() - self::PROBE) return 'unchecked';
		@unlink($probe);
		$paths = self::paths($token);
		if (count($answers) !== count($paths)) return 'unchecked';
		$state = 'protected';
		// The probe's content anywhere, or its name in the answer to a folder (a listing): an error page may repeat the address asked for.
		foreach (array_values($answers) as $index => $answer) {
			if (!is_string($answer) || str_contains($answer, self::secret($token)) || (!str_contains($paths[$index], $token) && str_contains($answer, $token))) $state = 'exposed';
		}
		$verdict = json_encode(['state' => $state, 'checked' => gmdate('Y-m-d\TH:i:s\Z'), 'place' => self::place($root)], JSON_UNESCAPED_SLASHES);
		$temporary = $root . '/' . self::VERDICT . '.' . bin2hex(random_bytes(8)) . '.tmp';
		if (@file_put_contents($temporary, $verdict) === false || !@rename($temporary, $root . '/' . self::VERDICT)) { @unlink($temporary); throw new RuntimeException('STORAGE_UNAVAILABLE', self::WRITE); }
		return $state;
	}

	// Creates the folders of $directory below the installation one by one, never through a symbolic link.
	private static function directory(string $directory): void
	{
		$base = realpath(BASE_PATH);
		if (!$base || !str_starts_with($directory, $base . '/')) throw new RuntimeException('STORAGE_UNAVAILABLE', self::PATH);
		$current = $base;
		foreach (explode('/', substr($directory, strlen($base) + 1)) as $part) {
			$current .= '/' . $part;
			if (is_link($current)) throw new RuntimeException('STORAGE_UNAVAILABLE', self::PATH);
			if (is_dir($current)) continue;
			if (!@mkdir($current, 0770) && !is_dir($current)) throw new RuntimeException('STORAGE_UNAVAILABLE', self::DIRECTORY);
		}
	}

	private static function root(?string $root): string
	{
		$root = realpath($root ?? BASE_PATH);
		if (!$root) throw new RuntimeException('STORAGE_UNAVAILABLE', self::PATH);
		return $root;
	}

	// The installation folder and the identity of its library folder: a verdict holds only for the folder it was made for.
	private static function place(string $root): string
	{
		$stat = @stat($root . '/' . self::LIBRARY);
		return $root . '|' . ($stat ? $stat['dev'] . ':' . $stat['ino'] : '');
	}

	// The probe, other spellings of its address, its thumbnail and the listings of its folders.
	private static function paths(string $token): array
	{
		$name = 'probe/' . $token . '.txt';
		return ['files/library/' . $name, 'FILES/Library/' . $name, 'files//library/' . $name, '%66iles/library/' . $name, 'files/library/' . $name . '?download=1',
			'cache/thumbs/files/library/' . $name, 'files/library/probe/', 'files/library/'];
	}

	private static function secret(string $token): string
	{
		return 'DEWAWI storage probe ' . hash('sha256', 'probe' . $token);
	}
}
