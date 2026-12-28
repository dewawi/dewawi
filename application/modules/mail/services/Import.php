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
	 * Files of a message as people count them: its $total stored parts without the images its HTML text embeds itself (an
	 * image part whose Content-ID the HTML names as cid:), such as logos and signature pictures. A part whose reference is
	 * not found, for instance in a shortened text, stays a file.
	 * @param list<array{contenttype: string, contentid: ?string}> $parts
	 */
	public static function fileCount(int $total, array $parts, ?string $html): int
	{
		return max(0, $total - count(array_filter($parts, static fn(array $part) => self::embedded($part, $html))));
	}

	/** An image part the HTML text embeds by its Content-ID (cid:), not a file of its own. */
	public static function embedded(array $part, ?string $html): bool
	{
		$id = (string)($part['contentid'] ?? '');
		return $id !== '' && $html !== null && str_starts_with(strtolower((string)$part['contenttype']), 'image/')
			&& preg_match('/cid:' . preg_quote($id, '/') . '(?=["\'\s>);&]|$)/i', $html) === 1;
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
	 * received time), seen (the server's \Seen flag at import, the initial read state) and arrival (a real new arrival in
	 * the INBOX, Mail_Service_Sync). An arrival not sent from the mailbox's own address becomes an open request in a shared
	 * mailbox (workstate) and is checked with AI where the mailbox does so automatically (Mail_Service_Ai::arrived());
	 * messages of personal mailboxes never get a work state.
	 * @return array{id: int, created: bool, status: string}
	 */
	public function import(int $clientId, int $mailboxId, string $raw, array $source = []): array
	{
		$parsed = DEEC_Mail_Parser::parse($raw);
		$sha256 = hash('sha256', $raw);
		$key = self::sourceKey($sha256, $source);
		$mailbox = $this->db->fetchRow('SELECT id, clientid, address, type, aimode FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0', [$clientId, $mailboxId]);
		if (!$mailbox) throw new RuntimeException('MAIL_MAILBOX_UNAVAILABLE');
		$existing = $this->existing($clientId, $mailboxId, $key);
		if ($existing) return $existing;

		$relative = Mail_Model_Database::rawPath($clientId, $mailboxId, $sha256);
		$created = $this->store($relative, $raw, $sha256);
		$from = $parsed['from'][0] ?? ['name' => '', 'address' => ''];
		$json = static fn(array $list) => $list ? json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : null;
		$received = ($source['internaldate'] ?? null) instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($source['internaldate'])->setTimezone(new DateTimeZone('UTC'))
			: ($parsed['received'] ?? $parsed['date'] ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
		// A real new arrival of the INBOX (Mail_Service_Sync), not sent from the mailbox's own address; in a shared mailbox a new request.
		$arrival = !empty($source['arrival']) && strcasecmp($from['address'], (string)$mailbox['address']) !== 0;
		$open = $arrival && $mailbox['type'] === 'shared';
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
				'attachmentcount' => count($parsed['attachments']), 'filecount' => self::fileCount(count($parsed['attachments']), $parsed['attachments'], $parsed['html']),
				'parsestatus' => $parsed['status'],
				'parseissues' => $parsed['issues'] ? substr(implode(',', $parsed['issues']), 0, 255) : null,
				'rawpath' => $relative, 'rawsize' => strlen($raw), 'rawsha256' => $sha256,
				'seenatimport' => empty($source['seen']) ? 0 : 1,
				'workstate' => $open ? 'open' : null, 'searchtext' => self::searchText($parsed['text'], $parsed['html'], $json($parsed['to']), $json($parsed['cc'])),
				'bulkkind' => $parsed['bulk']['kind'], 'bulkkey' => $parsed['bulk']['key'],
				// What a delivery report says and of which message, as read from its status and header parts only.
				'deliveryreport' => $parsed['delivery']['report'], 'deliveryfor' => $parsed['delivery']['for'],
				'created' => date('Y-m-d H:i:s'), 'createdby' => $this->actor,
			]);
			$id = (int)$this->db->lastInsertId();
			// The work item for AI hints is created with the message, so it proves its cause: this new arrival.
			if ($arrival) Mail_Service_Ai::arrived($this->db, $mailbox, $id, $sha256);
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
	private function store(string $relative, string $raw, string $sha256): bool { return Mail_Model_Database::store($relative, $raw, $sha256); }
}
