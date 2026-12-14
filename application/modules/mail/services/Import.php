<?php

// Stores one untrusted RFC 5322 source for an explicitly selected mailbox. Callers authorize the mailbox scope.
class Mail_Service_Import
{
	private Zend_Db_Adapter_Abstract $db;
	private int $actor;

	public function __construct(Zend_Db_Adapter_Abstract $db, int $actor = 0)
	{
		$this->db = $db;
		$this->actor = $actor;
	}

	public const SEARCH_TEXT = 65536;

	// Import identity: the exact source bytes; IMAP identity: folder, UIDVALIDITY and UID.
	public static function sourceKey(string $sha256, array $source = []): string
	{
		$type = $source['type'] ?? 'import';
		if ($type === 'import') return hash('sha256', "import\0" . $sha256);
		$folder = (string)($source['folder'] ?? '');
		$validity = filter_var($source['uidvalidity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
		$uid = filter_var($source['uid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 4294967295]]);
		if ($type !== 'imap' || !preg_match('/^[\x20-\x7e]{1,255}$/D', $folder) || !$validity || !$uid) throw new InvalidArgumentException('MAIL_SOURCE_INVALID');
		return hash('sha256', "imap\0" . $folder . "\0" . $validity . "\0" . $uid);
	}

	/**
	 * Bounded plain text for the full-text index: recipient and CC names and addresses (stored JSON lists),
	 * then the text part, otherwise the visible text of the HTML part.
	 */
	public static function searchText(?string $text, ?string $html, ?string $recipients = null, ?string $cc = null): ?string
	{
		if (($text === null || trim($text) === '') && $html !== null) {
			$html = preg_replace('#<(script|style|head|title)\b[^>]*>.*?</\1\s*>#is', ' ', $html) ?? '';
			$text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/li|/tr|/h[1-6])\b[^>]*>#i', "\n", $html) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}
		$addresses = [];
		foreach ([$recipients, $cc] as $list) foreach ((array)json_decode((string)$list, true) as $item) if (is_array($item)) $addresses[] = trim(($item['name'] ?? '') . ' ' . ($item['address'] ?? ''));
		$text = trim(preg_replace('/\s+/u', ' ', implode(' ', $addresses) . ' ' . $text) ?? '');
		return $text === '' ? null : mb_substr($text, 0, self::SEARCH_TEXT, 'UTF-8');
	}

	/**
	 * $source for IMAP: type, folder, uidvalidity, uid and optionally internaldate (DateTimeInterface, used as the
	 * received time), seen (the server's \Seen flag at import, the initial read state) and open (a new request of a shared
	 * mailbox, Mail_Service_Sync; not for messages sent from the mailbox's own address).
	 * @return array{id: int, created: bool, status: string}
	 */
	public function import(int $clientId, int $mailboxId, string $raw, array $source = []): array
	{
		$parsed = DEEC_Mail_Parser::parse($raw);
		$sha256 = hash('sha256', $raw);
		$key = self::sourceKey($sha256, $source);
		$mailbox = $this->db->fetchRow('SELECT id, address FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0', [$clientId, $mailboxId]);
		if (!$mailbox) throw new RuntimeException('MAIL_MAILBOX_UNAVAILABLE');
		$existing = $this->existing($clientId, $mailboxId, $key);
		if ($existing) return $existing;

		$relative = Mail_Model_Database::rawPath($clientId, $mailboxId, $sha256);
		$created = $this->store($relative, $raw, $sha256);
		$from = $parsed['from'][0] ?? ['name' => '', 'address' => ''];
		$json = static fn(array $list) => $list ? json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null;
		$received = ($source['internaldate'] ?? null) instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($source['internaldate'])->setTimezone(new DateTimeZone('UTC'))
			: ($parsed['received'] ?? $parsed['date'] ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
		$this->db->beginTransaction();
		try {
			$this->db->insert('mailmessage', [
				'clientid' => $clientId, 'mailboxid' => $mailboxId, 'sourcekey' => $key, 'source' => $source['type'] ?? 'import',
				'folder' => $source['folder'] ?? null, 'uidvalidity' => $source['uidvalidity'] ?? null, 'uid' => $source['uid'] ?? null,
				'messageid' => $parsed['messageid'], 'inreplyto' => $parsed['inreplyto'], 'threadreferences' => $parsed['references'],
				'fromname' => $from['name'] !== '' ? $from['name'] : null, 'fromaddress' => $from['address'] !== '' ? $from['address'] : null,
				'replyto' => $json($parsed['replyto']), 'recipients' => $json($parsed['to']), 'cc' => $json($parsed['cc']),
				'subject' => $parsed['subject'], 'sentutc' => $parsed['date'] ? $parsed['date']->format('Y-m-d H:i:s') : null,
				'receivedutc' => $received->format('Y-m-d H:i:s'), 'bodytext' => $parsed['text'], 'bodyhtml' => $parsed['html'],
				'attachmentcount' => count($parsed['attachments']), 'parsestatus' => $parsed['status'],
				'parseissues' => $parsed['issues'] ? substr(implode(',', $parsed['issues']), 0, 255) : null,
				'rawpath' => $relative, 'rawsize' => strlen($raw), 'rawsha256' => $sha256,
				'seenatimport' => empty($source['seen']) ? 0 : 1,
				'workstate' => !empty($source['open']) && strcasecmp($from['address'], (string)$mailbox['address']) !== 0 ? 'open' : null, 'searchtext' => self::searchText($parsed['text'], $parsed['html'], $json($parsed['to']), $json($parsed['cc'])),
				'created' => date('Y-m-d H:i:s'), 'createdby' => $this->actor,
			]);
			$id = (int)$this->db->lastInsertId();
			if (($source['type'] ?? 'import') === 'imap') $this->db->insert('mailmessagesource', ['clientid' => $clientId, 'mailboxid' => $mailboxId, 'sourcekey' => $key, 'mailmessageid' => $id, 'created' => gmdate('Y-m-d H:i:s')]);
			foreach ($parsed['attachments'] as $attachment) {
				$this->db->insert('mailattachment', ['clientid' => $clientId, 'mailmessageid' => $id] + array_intersect_key($attachment, array_flip(['ordering', 'filename', 'contenttype', 'disposition', 'contentid', 'size', 'sha256'])));
			}
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			// A concurrent import of the same source won the unique key; report that stored message.
			$previous = $exception->getPrevious();
			if ($previous instanceof PDOException && (int)($previous->errorInfo[1] ?? 0) === 1062 && ($existing = $this->existing($clientId, $mailboxId, $key))) return $existing;
			if ($created && !$this->referenced($relative)) @unlink(realpath(BASE_PATH) . '/' . $relative);
			throw $exception;
		}
		return ['id' => $id, 'created' => true, 'status' => $parsed['status']];
	}

	// A source is known by its original key or by an IMAP location linked to the message later.
	private function existing(int $clientId, int $mailboxId, string $key): ?array
	{
		$row = $this->db->fetchRow('SELECT m.id, m.parsestatus FROM mailmessage m WHERE m.clientid = ? AND m.mailboxid = ? AND (m.sourcekey = ? OR m.id = (SELECT s.mailmessageid FROM mailmessagesource s WHERE s.clientid = ? AND s.mailboxid = ? AND s.sourcekey = ?)) ORDER BY m.id LIMIT 1',
			[$clientId, $mailboxId, $key, $clientId, $mailboxId, $key]);
		return $row ? ['id' => (int)$row['id'], 'created' => false, 'status' => $row['parsestatus']] : null;
	}

	private function referenced(string $relative): bool
	{
		return (bool)$this->db->fetchOne('SELECT 1 FROM mailmessage WHERE rawpath = ? LIMIT 1', [$relative]);
	}

	// Returns true only when this call created the file.
	private function store(string $relative, string $raw, string $sha256): bool
	{
		$target = realpath(BASE_PATH) . '/' . $relative;
		DEEC_Emailattachment::checkPath($target);
		if (file_exists($target)) {
			if (is_link($target) || !is_file($target) || !hash_equals($sha256, (string)hash_file('sha256', $target))) throw new RuntimeException('MAIL_STORAGE_CONFLICT');
			return false;
		}
		$this->directory(dirname($target));
		$temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
		$handle = @fopen($temporary, 'xb');
		if (!$handle) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE');
		try {
			if (fwrite($handle, $raw) !== strlen($raw) || !fflush($handle) || (function_exists('fsync') && !fsync($handle))) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE');
		} catch (Throwable $exception) { fclose($handle); @unlink($temporary); throw $exception; }
		fclose($handle);
		chmod($temporary, 0640);
		if (!hash_equals($sha256, (string)hash_file('sha256', $temporary))) { @unlink($temporary); throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE'); }
		// link() never replaces a file that a parallel import completed in the meantime.
		if (!@link($temporary, $target)) {
			@unlink($temporary);
			if (is_file($target) && !is_link($target) && hash_equals($sha256, (string)hash_file('sha256', $target))) return false;
			throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE');
		}
		@unlink($temporary);
		return true;
	}

	private function directory(string $directory): void
	{
		$base = realpath(BASE_PATH);
		if (!$base || !str_starts_with($directory, $base . '/')) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE');
		$current = $base;
		foreach (explode('/', substr($directory, strlen($base) + 1)) as $part) {
			$current .= '/' . $part;
			if (is_link($current)) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE');
			if (is_dir($current)) continue;
			if (!@mkdir($current, 0770) && !is_dir($current)) throw new RuntimeException('MAIL_STORAGE_UNAVAILABLE');
		}
	}
}
