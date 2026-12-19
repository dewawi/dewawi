<?php

class Mail_Model_Database
{
	private static ?Zend_Db_Adapter_Abstract $source = null;
	private static ?Zend_Db_Adapter_Abstract $adapter = null;
	// The step of store() that failed: path (outside the installation or a symbolic link), folder, writing, completing.
	public const STORAGE_PATH = 1;
	public const STORAGE_DIRECTORY = 2;
	public const STORAGE_WRITE = 3;
	public const STORAGE_LINK = 4;

	// Message content needs utf8mb4 even where the application connection still uses utf8.
	public static function adapter(): Zend_Db_Adapter_Abstract
	{
		$default = Zend_Db_Table::getDefaultAdapter();
		$config = $default->getConfig();
		if (strtolower((string)($config['charset'] ?? '')) === 'utf8mb4') return $default;
		if (self::$source !== $default) {
			$class = get_class($default);
			self::$adapter = new $class(array_replace($config, ['charset' => 'utf8mb4']));
			self::$source = $default;
		}
		return self::$adapter;
	}

	// Private, content-addressed original source below files/mail; never reachable through public routes.
	public static function rawPath(int $clientId, int $mailboxId, string $sha256): string
	{
		if ($mailboxId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) throw new InvalidArgumentException('Invalid mail storage context');
		return 'files/mail/' . (new DEEC_Directory())->getShortUrl($clientId) . '/' . $mailboxId . '/' . substr($sha256, 0, 2) . '/' . $sha256 . '.eml';
	}

	/**
	 * Writes a private file below the installation once (content-addressed: an existing file must have the same SHA-256).
	 * Returns true only when this call created the file. @throws RuntimeException MAIL_STORAGE_UNAVAILABLE (code: the step that
	 * failed, STORAGE_*), MAIL_STORAGE_CONFLICT
	 */
	public static function store(string $relative, string $raw, string $sha256): bool
	{
		$target = realpath(BASE_PATH) . '/' . $relative;
		try { DEEC_Emailattachment::checkPath($target); }
		catch (InvalidArgumentException $exception) { throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_PATH, $exception); }
		if (file_exists($target)) {
			if (is_link($target) || !is_file($target) || !hash_equals($sha256, (string)hash_file('sha256', $target))) throw new RuntimeException('MAIL_STORAGE_CONFLICT');
			return false;
		}
		self::directory(dirname($target));
		$temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = @fopen($temporary, 'xb');
		if (!$handle) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_WRITE);
		try {
			if (fwrite($handle, $raw) !== strlen($raw) || !fflush($handle) || (function_exists('fsync') && !fsync($handle))) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_WRITE);
		} catch (Throwable $exception) { fclose($handle); @unlink($temporary); throw $exception; }
		fclose($handle);
		chmod($temporary, 0640);
		if (!hash_equals($sha256, (string)hash_file('sha256', $temporary))) { @unlink($temporary); throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_WRITE); }
		// link() never replaces a file that a parallel write completed in the meantime.
		if (!@link($temporary, $target)) {
			@unlink($temporary);
			if (is_file($target) && !is_link($target) && hash_equals($sha256, (string)hash_file('sha256', $target))) return false;
			throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_LINK);
		}
		@unlink($temporary);
		return true;
	}

	/** Delivers a file of a message as a download, never rendered inline: the declared type of an attachment is not used. */
	public static function download(Zend_Controller_Response_Abstract $response, string $filename, string $content, bool $head): void
	{
		$fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename);
		$response->setHeader('Content-Type', 'application/octet-stream', true)
			->setHeader('Content-Disposition', 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename), true)
			->setHeader('Content-Length', (string)strlen($content), true)
			->setHeader('X-Content-Type-Options', 'nosniff', true)
			->setHeader('Cache-Control', 'private, no-store', true)
			->setBody($head ? '' : $content);
	}

	/** Content of a private file written by store(), only when size and SHA-256 still match. @throws RuntimeException MAIL_ORIGINAL_UNAVAILABLE */
	public static function read(string $relative, int $size, string $sha256): string
	{
		$path = realpath(BASE_PATH) . '/' . $relative;
		DEEC_Emailattachment::checkPath($path);
		$raw = is_file($path) && !is_link($path) ? file_get_contents($path) : false;
		if (!is_string($raw) || strlen($raw) !== $size || !hash_equals($sha256, hash('sha256', $raw))) throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404);
		return $raw;
	}

	/** Removes a private file of the mail storage (drafts only); a missing file is no error. */
	public static function remove(string $relative): void
	{
		if (!preg_match('#^files/mail/[A-Za-z0-9/_-]+/draft/[0-9]+/[a-f0-9]{64}$#D', $relative)) throw new InvalidArgumentException('Invalid draft file');
		$path = realpath(BASE_PATH) . '/' . $relative;
		DEEC_Emailattachment::checkPath($path);
		if (is_file($path) && !is_link($path)) @unlink($path);
		@rmdir(dirname($path));
	}

	/** Private paths of drafts (uploaded attachments) and of prepared outgoing messages. */
	public static function draftPath(int $clientId, int $draftId, string $sha256): string
	{
		if ($draftId < 1 || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) throw new InvalidArgumentException('Invalid mail storage context');
		return 'files/mail/' . (new DEEC_Directory())->getShortUrl($clientId) . '/draft/' . $draftId . '/' . $sha256;
	}

	public static function sendPath(int $clientId, string $sha256): string
	{
		if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) throw new InvalidArgumentException('Invalid mail storage context');
		return 'files/mail/' . (new DEEC_Directory())->getShortUrl($clientId) . '/send/' . substr($sha256, 0, 2) . '/' . $sha256 . '.eml';
	}

	// A file of the tenant's company knowledge (Mail_Service_Knowledge), content-addressed.
	public static function knowledgePath(int $clientId, string $sha256): string
	{
		if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) throw new InvalidArgumentException('Invalid mail storage context');
		return 'files/mail/' . (new DEEC_Directory())->getShortUrl($clientId) . '/knowledge/' . substr($sha256, 0, 2) . '/' . $sha256;
	}

	private static function directory(string $directory): void
	{
		$base = realpath(BASE_PATH);
		if (!$base || !str_starts_with($directory, $base . '/')) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_PATH);
		$current = $base;
		foreach (explode('/', substr($directory, strlen($base) + 1)) as $part) {
			$current .= '/' . $part;
			if (is_link($current)) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_PATH);
			if (is_dir($current)) continue;
			if (!@mkdir($current, 0770) && !is_dir($current)) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE', self::STORAGE_DIRECTORY);
		}
	}
}
