<?php

// Every read is limited to the selected tenant and to mailboxes the current user is an explicit member of.
// Administrator status, module ACL defaults and parent/child tenant sharing grant no mailbox access.
class Mail_Model_Inbox
{
	public const PAGE_SIZE = 50;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$context = DEEC_Mail_Access::context();
		if (!$context) throw new RuntimeException('MAIL_DENIED', 403);
		[$this->clientId, $this->userId] = $context;
		$this->db = $db ?? Mail_Model_Database::adapter();
	}

	private function mailboxSelect(): Zend_Db_Select
	{
		return $this->db->select()->from(['b' => 'mailbox'], ['id', 'name', 'address'])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = b.clientid AND mu.mailboxid = b.id', [])
			->where('b.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0');
	}

	public function mailboxes(): array
	{
		return $this->db->fetchAll($this->mailboxSelect()->order(['b.name', 'b.id']));
	}

	public function messages(?int $mailboxId, int $page): array
	{
		if ($mailboxId !== null && !$this->db->fetchOne($this->mailboxSelect()->where('b.id = ?', $mailboxId))) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$select = $this->db->select()->from(['m' => 'mailmessage'], [])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0');
		if ($mailboxId !== null) $select->where('m.mailboxid = ?', $mailboxId);
		$total = (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		$pages = max(1, (int)ceil($total / self::PAGE_SIZE));
		$page = min(max(1, $page), $pages);
		$rows = $this->db->fetchAll($select->columns(['m.id', 'm.mailboxid', 'm.fromname', 'm.fromaddress', 'm.subject', 'm.receivedutc', 'm.attachmentcount', 'm.parsestatus', 'mailbox' => 'b.name'])
			->order(['m.receivedutc DESC', 'm.id DESC'])->limit(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE));
		return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
	}

	// Missing and foreign messages are indistinguishable to the caller.
	public function message(int $id): array
	{
		$row = $this->db->fetchRow($this->db->select()->from(['m' => 'mailmessage'])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', ['mailbox' => 'name', 'mailboxaddress' => 'address'])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->where('m.id = ?', $id)->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0'));
		if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		foreach (['replyto', 'recipients', 'cc'] as $field) $row[$field] = $row[$field] !== null ? (array)json_decode($row[$field], true) : [];
		$row['attachments'] = $this->db->fetchAll('SELECT id, ordering, filename, contenttype, disposition, size FROM mailattachment WHERE clientid = ? AND mailmessageid = ? ORDER BY ordering', [$this->clientId, $id]);
		return $row;
	}

	/** @return array{filename: string, content: string} */
	public function attachment(int $id): array
	{
		$attachment = $this->db->fetchRow('SELECT mailmessageid, ordering, filename, size, sha256 FROM mailattachment WHERE id = ? AND clientid = ?', [$id, $this->clientId]);
		if (!$attachment) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$message = $this->message((int)$attachment['mailmessageid']);
		$raw = $this->original($message);
		foreach (DEEC_Mail_Parser::parse($raw, true)['attachments'] as $part) {
			if ($part['ordering'] !== (int)$attachment['ordering']) continue;
			if ($part['size'] !== (int)$attachment['size'] || !hash_equals((string)$attachment['sha256'], $part['sha256'])) break;
			// Bytes that cannot be proven identical to the sent file are never delivered.
			if (!$part['exact']) throw new RuntimeException('MAIL_ATTACHMENT_UNVERIFIED', 409);
			return ['filename' => $attachment['filename'], 'content' => $part['content']];
		}
		throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404);
	}

	/** Orderings of attachments whose original bytes cannot be verified; parses only flagged messages. */
	public function unverifiedAttachments(array $message): array
	{
		if (!$message['attachments'] || !in_array('attachment_unverified', explode(',', (string)$message['parseissues']), true)) return [];
		try { $parts = DEEC_Mail_Parser::parse($this->original($message))['attachments']; }
		catch (Exception $exception) { return array_map('intval', array_column($message['attachments'], 'ordering')); }
		return array_column(array_filter($parts, fn(array $part) => !$part['exact']), 'ordering');
	}

	private function original(array $message): string
	{
		$expected = Mail_Model_Database::rawPath((int)$message['clientid'], (int)$message['mailboxid'], (string)$message['rawsha256']);
		if (!hash_equals($expected, (string)$message['rawpath'])) throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404);
		$path = realpath(BASE_PATH) . '/' . $expected;
		DEEC_Emailattachment::checkPath($path);
		$raw = is_file($path) && !is_link($path) ? file_get_contents($path) : false;
		if (!is_string($raw) || strlen($raw) !== (int)$message['rawsize'] || !hash_equals((string)$message['rawsha256'], hash('sha256', $raw))) throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404);
		return $raw;
	}
}
