<?php

/**
 * Upload of large manufacturer documents in parts for a processing case (docs/documents.md, "Large manufacturer
 * documents"): the browser sends a PDF in parts of PART bytes; a request holds one part and never reads the document.
 * The background reader (Items_Service_SourceWorker::uploads()) stores a complete upload in the documents of the home
 * tenant as an upload of its user and adds it to the case; until then the parts lie below
 * files/library/upload/<home tenant>/<token>/ and are removed after HOURS hours.
 *
 * - Only for a user who manages the documents of their home tenant (Application_Service_Documents::home()) and edits
 *   items, checked on every request; an upload belongs to its user and home tenant, which upload.json names.
 * - The storage of the documents must be protected from the web (DEEC_Storage::protection()); no component of a path
 *   may be a link. Tokens are 32 hex characters, checked before any path is built; file names never become a path.
 * - At most USER unfinished uploads per user and TENANT per tenant; with the complete ones that wait for the background
 *   step their sizes together at most TENANT times the limit, and free space for the file (or part) and RESERVE, all
 *   checked under a lock of the tenant.
 * - A part is written to a new temporary file, at most its expected length plus one byte, hashed on the way, and only
 *   then put in place under the lock of the upload; the same part again with the same bytes is no error.
 * Errors are codes of CODES only, never a path or content.
 */
final class Items_Service_SourceUpload
{
	public const PART = 4194304;
	public const USER = 2;
	public const TENANT = 4;
	public const HOURS = 24;
	public const RESERVE = 1073741824;
	public const ROOT = DEEC_Storage::LIBRARY . '/upload';
	public const CODES = ['name', 'size', 'parts', 'quota', 'space', 'case', 'forbidden', 'notfound', 'conflict', 'type', 'incomplete', 'busy', 'expired', 'storage', 'failed'];

	private Application_Service_Documents $documents;
	private int $userId;

	/** @throws DomainException forbidden */
	public function __construct()
	{
		$documents = Application_Service_Documents::home();
		if (!$documents || !$documents->manager() || !Items_Service_Source::allowed()) throw new DomainException('forbidden');
		$this->documents = $documents;
		$this->userId = $documents->userId();
	}

	/**
	 * A new upload of $name with $size bytes for the open case $jobId of the item tenant. Returns its token and the number
	 * of its parts. @throws DomainException with a code of CODES
	 */
	public function start(string $name, int $size, int $jobId): array
	{
		if (!self::name($name)) throw new DomainException('name');
		if ($size < 1 || $size > Items_Service_Source::limit()) throw new DomainException('size');
		$items = new Items_Model_DbTable_Item();
		if (!$items->getAdapter()->fetchOne('SELECT 1 FROM sourcejob WHERE clientid = ? AND id = ? AND closed IS NULL', [$items->getClientId(), $jobId])) throw new DomainException('case');
		$tenant = self::tenant($this->documents->clientId());
		return self::locked($tenant . '/.lock', true, function () use ($tenant, $name, $size, $jobId, $items): array {
			$open = $mine = $bytes = 0;
			foreach (self::tokens($tenant) as $token) {
				$upload = self::load($tenant, $token);
				// Stored, refused and expired uploads no longer count; the background step removes them.
				if ($upload === null || in_array($upload['state'], ['imported', 'failed'], true) || $upload['state'] === 'open' && $upload['created'] < time() - self::HOURS * 3600) continue;
				if ($upload['state'] === 'open') {
					$open++;
					$mine += (int)($upload['user'] === $this->userId);
				}
				$bytes += $upload['size'];
			}
			if ($mine >= self::USER || $open >= self::TENANT || $bytes + $size > self::TENANT * Items_Service_Source::limit()) throw new DomainException('quota');
			if (!self::room($tenant, $size)) throw new DomainException('space');
			$token = bin2hex(random_bytes(16));
			if (!@mkdir($tenant . '/' . $token, 0770) || !@chmod($tenant . '/' . $token, 0770)) throw new DomainException('storage');
			$client = Zend_Registry::get('Client');
			self::save($tenant, $token, ['tenant' => $this->documents->clientId(), 'client' => (int)($client['selected'] ?? $client['id']), 'itemclient' => $items->getClientId(), 'user' => $this->userId,
				'job' => $jobId, 'name' => $name, 'size' => $size, 'parts' => self::parts($size), 'received' => [], 'state' => 'open', 'created' => time(), 'finished' => null, 'result' => null, 'version' => null, 'file' => null]);
			return ['token' => $token, 'parts' => self::parts($size), 'part' => self::PART];
		});
	}

	/**
	 * Part $index of an upload from $input (the raw body of the request, $length bytes by its Content-Length). Returns the
	 * parts received. @throws DomainException with a code of CODES
	 */
	public function part(string $token, int $index, ?int $length, $input): array
	{
		[$tenant, $upload] = $this->own($token);
		if ($upload['state'] !== 'open') throw new DomainException('conflict');
		if ($index < 1 || $index > $upload['parts']) throw new DomainException('parts');
		$expected = $index < $upload['parts'] ? self::PART : $upload['size'] - self::PART * ($upload['parts'] - 1);
		if ($length !== $expected) throw new DomainException('size');
		if (!self::room($tenant, $expected)) throw new DomainException('space');
		$directory = $tenant . '/' . $token;
		$temporary = $directory . '/part-' . $index . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = @fopen($temporary, 'xb');
		if (!$handle) throw new DomainException('storage');
		$hash = hash_init('sha256');
		$written = 0;
		$head = '';
		try {
			while ($written <= $expected && !feof($input)) {
				$chunk = fread($input, min(1048576, $expected + 1 - $written));
				if ($chunk === false || $chunk === '') break;
				if ($written < 1024) $head .= substr($chunk, 0, 1024 - $written);
				hash_update($hash, $chunk);
				if (fwrite($handle, $chunk) !== strlen($chunk)) throw new DomainException('storage');
				$written += strlen($chunk);
			}
			fclose($handle);
			$handle = null;
			if ($written !== $expected) throw new DomainException('size');
			if ($index === 1 && !str_starts_with(ltrim($head), '%PDF-')) throw new DomainException('type');
			$sha = hash_final($hash);
			chmod($temporary, 0640);
			return self::locked($directory . '/lock', false, function () use ($tenant, $token, $index, $sha, $temporary, $directory): array {
				$upload = self::load($tenant, $token);
				if ($upload === null || $upload['state'] !== 'open') throw new DomainException('conflict');
				if (isset($upload['received'][$index])) {
					if (!hash_equals($upload['received'][$index], $sha)) throw new DomainException('conflict');
				} elseif (!@rename($temporary, $directory . '/part-' . $index)) {
					throw new DomainException('storage');
				}
				$upload['received'][$index] = $sha;
				self::save($tenant, $token, $upload);
				return ['received' => self::received($upload)];
			});
		} finally {
			if ($handle) fclose($handle);
			if (is_file($temporary)) @unlink($temporary);
		}
	}

	/** The state of an own upload: parts received, and after the background step its result. */
	public function status(string $token): array
	{
		[, $upload] = $this->own($token);
		return ['state' => $upload['state'], 'parts' => $upload['parts'], 'received' => self::received($upload), 'result' => $upload['result'], 'file' => $upload['file']];
	}

	/** Marks an own upload with all its parts complete for the background step. @throws DomainException incomplete */
	public function finish(string $token): array
	{
		[$tenant] = $this->own($token);
		return self::locked($tenant . '/' . $token . '/lock', false, static function () use ($tenant, $token): array {
			$upload = self::load($tenant, $token);
			if ($upload === null) throw new DomainException('notfound');
			if ($upload['state'] === 'open') {
				if (count($upload['received']) !== $upload['parts']) throw new DomainException('incomplete');
				$upload['state'] = 'complete';
				self::save($tenant, $token, $upload);
			}
			return ['state' => $upload['state']];
		});
	}

	/** Removes an own upload that is not being stored. */
	public function cancel(string $token): void
	{
		[$tenant] = $this->own($token);
		if (!self::remove($tenant, $token)) throw new DomainException('busy');
	}

	// An upload of the user in their home tenant: [tenant folder, upload]; anything else is not found.
	private function own(string $token): array
	{
		if (!preg_match('/^[0-9a-f]{32}$/D', $token)) throw new DomainException('notfound');
		$tenant = self::tenant($this->documents->clientId());
		$upload = self::load($tenant, $token);
		if ($upload === null || $upload['tenant'] !== $this->documents->clientId() || $upload['user'] !== $this->userId) throw new DomainException('notfound');
		if ($upload['state'] === 'open' && $upload['created'] < time() - self::HOURS * 3600) throw new DomainException('expired');
		return [$tenant, $upload];
	}

	/** Whether a file name is a plain name of a PDF: no path, no control characters, at most 255 bytes. */
	public static function name(string $name): bool
	{
		return $name !== '' && strlen($name) <= 255 && mb_check_encoding($name, 'UTF-8') && !preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name) && $name !== '.' && $name !== '..' && (bool)preg_match('/\.pdf$/iD', $name);
	}

	public static function parts(int $size): int
	{
		return max(1, intdiv($size + self::PART - 1, self::PART));
	}

	/**
	 * The folder of the uploads of a tenant, created when missing: only below protected storage, no component a link.
	 * @throws DomainException storage
	 */
	public static function tenant(int $clientId): string
	{
		if ($clientId < 1 || DEEC_Storage::protection()['state'] !== 'protected') throw new DomainException('storage');
		$base = realpath(BASE_PATH);
		$path = $base . '/' . self::ROOT . '/' . $clientId;
		try { DEEC_Emailattachment::checkPath($path); }
		catch (InvalidArgumentException $exception) { throw new DomainException('storage'); }
		$current = $base;
		foreach (explode('/', self::ROOT . '/' . $clientId) as $part) {
			$current .= '/' . $part;
			if (is_link($current)) throw new DomainException('storage');
			if (!is_dir($current) && (!@mkdir($current, 0770) || !@chmod($current, 0770)) && !is_dir($current)) throw new DomainException('storage');
		}
		if (realpath($path) !== $path) throw new DomainException('storage');
		return $path;
	}

	/** The tokens of the uploads in a tenant folder (directories with a valid name only, never a link). */
	public static function tokens(string $tenant): array
	{
		$tokens = [];
		foreach (scandir($tenant) ?: [] as $entry) if (preg_match('/^[0-9a-f]{32}$/D', $entry) && !is_link($tenant . '/' . $entry) && is_dir($tenant . '/' . $entry)) $tokens[] = $entry;
		return $tokens;
	}

	/** upload.json of an upload, or null when it is missing, a link or not of the expected form. */
	public static function load(string $tenant, string $token): ?array
	{
		$path = $tenant . '/' . $token . '/upload.json';
		if (is_link($tenant . '/' . $token) || is_link($path) || !is_file($path)) return null;
		$upload = json_decode((string)file_get_contents($path, false, null, 0, 65536), true);
		$ints = ['tenant', 'client', 'itemclient', 'user', 'job', 'size', 'parts', 'created'];
		if (!is_array($upload) || array_filter($ints, static fn(string $key) => !is_int($upload[$key] ?? null)) || !is_string($upload['name'] ?? null) || !is_array($upload['received'] ?? null)
			|| !in_array($upload['state'] ?? null, ['open', 'complete', 'imported', 'failed'], true)) return null;
		$received = [];
		foreach ($upload['received'] as $index => $sha) if (is_string($sha) && preg_match('/^[0-9a-f]{64}$/D', $sha) && (int)$index >= 1 && (int)$index <= $upload['parts']) $received[(int)$index] = $sha;
		$upload['received'] = $received;
		return $upload;
	}

	public static function save(string $tenant, string $token, array $upload): void
	{
		$path = $tenant . '/' . $token . '/upload.json';
		$temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$upload['received'] = (object)$upload['received'];
		if (@file_put_contents($temporary, json_encode($upload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX) === false || !@chmod($temporary, 0640) || !@rename($temporary, $path)) {
			@unlink($temporary);
			throw new DomainException('storage');
		}
	}

	/**
	 * Removes an upload folder under its lock, without waiting: only the fixed names in it (a link is unlinked, never
	 * followed), then the folder. Returns false when the upload is busy.
	 */
	public static function remove(string $tenant, string $token): bool
	{
		if (!preg_match('/^[0-9a-f]{32}$/D', $token)) return false;
		$directory = $tenant . '/' . $token;
		if (is_link($directory)) return @unlink($directory);
		try {
			self::locked($directory . '/lock', false, static function () use ($directory): void {
				foreach (scandir($directory) ?: [] as $entry) {
					if (preg_match('/^(?:upload\.json(?:\.[0-9a-f]{16}\.tmp)?|part-[1-9]\d{0,3}(?:\.[0-9a-f]{16}\.tmp)?)$/D', $entry)) @unlink($directory . '/' . $entry);
				}
			});
		} catch (DomainException $exception) {
			return false;
		}
		@unlink($directory . '/lock');
		return @rmdir($directory);
	}

	/** Whether the folder has room for $bytes more and the reserve. */
	public static function room(string $folder, int $bytes): bool
	{
		$free = @disk_free_space($folder);
		return $free !== false && $free >= $bytes + self::RESERVE;
	}

	/**
	 * Runs $run under an exclusive lock of the file $path (created 0640 when missing, never a link); without $wait a held
	 * lock gives busy. @throws DomainException busy or storage
	 */
	public static function locked(string $path, bool $wait, callable $run)
	{
		if (is_link($path)) throw new DomainException('storage');
		$handle = @fopen($path, 'c');
		if (!$handle) throw new DomainException('storage');
		try {
			@chmod($path, 0640);
			if (!flock($handle, LOCK_EX | ($wait ? 0 : LOCK_NB))) throw new DomainException('busy');
			return $run();
		} finally {
			fclose($handle);
		}
	}

	private static function received(array $upload): array
	{
		$parts = array_keys($upload['received']);
		sort($parts);
		return $parts;
	}
}
