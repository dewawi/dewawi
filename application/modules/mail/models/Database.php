<?php

class Mail_Model_Database
{
	private static ?Zend_Db_Adapter_Abstract $source = null;
	private static ?Zend_Db_Adapter_Abstract $adapter = null;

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
	 * Writes a private file below the installation once (DEEC_Storage::write()). Returns true only when this call created
	 * the file. @throws RuntimeException MAIL_STORAGE_UNAVAILABLE (code: the step that failed, DEEC_Storage::PATH and
	 * following), MAIL_STORAGE_CONFLICT
	 */
	public static function store(string $relative, string $raw, string $sha256): bool
	{
		try { return DEEC_Storage::write($relative, $raw, $sha256); }
		catch (RuntimeException $exception) { throw new RuntimeException('MAIL_' . $exception->getMessage(), $exception->getCode(), $exception); }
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
		try { return DEEC_Storage::read($relative, $size, $sha256); }
		catch (RuntimeException $exception) { throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404, $exception); }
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

	// The older place of a document's file (company knowledge), content-addressed; new files go to the protected library
	// once it is checked (Application_Service_DocumentStorage::place()).
	public static function knowledgePath(int $clientId, string $sha256): string
	{
		if (!preg_match('/^[a-f0-9]{64}$/D', $sha256)) throw new InvalidArgumentException('Invalid mail storage context');
		return 'files/mail/' . (new DEEC_Directory())->getShortUrl($clientId) . '/knowledge/' . substr($sha256, 0, 2) . '/' . $sha256;
	}
}
