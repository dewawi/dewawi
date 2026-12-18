<?php

/**
 * "Anhang prüfen": the text of an attachment, read locally on a user's explicit request (Mail_Service_Text, no AI call,
 * no cost) and kept with the attachment for every user who may read its message (mailattachmenttext). Only what the
 * user may download is read: the message must be visible to the user and the attachment's bytes proven identical to
 * the original (Mail_Model_Inbox::attachment()); unverified parts and images (logos, signature graphics) are never
 * offered. Whether checked attachment text may go to the external AI with a reply suggestion is a separate decision of
 * the tenant's administrators (released(), off by default); its revision counts every change, so a suggestion written
 * with it is never continued or taken after the release ends, also when it is given again at once.
 */
final class Mail_Service_AttachmentText
{
	// What an attachment passes to a suggestion at most, and how many attachments; how much of its text is searched for
	// item numbers (locally, never sent).
	public const EXCERPT = 3000;
	public const SOURCES = 2;
	public const TERMS = 200000;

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

	/** Whether the text of a message points to its attachment ("siehe Anlage", "attached") or the message has no own text. */
	public static function pointsToAttachment(array $message): bool
	{
		$input = Mail_Service_Ai::input(Mail_Model_Inbox::readable($message));
		if ($input['status'] !== 'ok') return ($input['reason'] ?? '') === 'attachment';
		return self::pointer($input['text']);
	}

	/** Whether a text points to an attachment, or has no text of its own. */
	public static function pointer(string $text): bool
	{
		return trim($text) === '' || (bool)preg_match('/\b(anlage|anhang|angehängt|beigefügt|beiliegend|attach(ed|ment)|enclosed)\b/iu', $text);
	}

	/**
	 * Messages with an attachment that could be checked (PDF or plain text) but has no readable check of its bytes.
	 * @param int[] $messageIds
	 * @return int[]
	 */
	public function unread(array $messageIds): array
	{
		if (!$messageIds) return [];
		$ids = [];
		foreach ($this->db->fetchAll("SELECT a.mailmessageid, a.filename, a.contenttype FROM mailattachment a LEFT JOIN mailattachmenttext t ON t.clientid = a.clientid AND t.mailattachmentid = a.id"
			. " AND t.sha256 = a.sha256 AND t.status IN ('ok', 'partial') WHERE a.clientid = ? AND t.id IS NULL AND a.mailmessageid IN (" . implode(',', array_map('intval', $messageIds)) . ')', [$this->clientId]) as $row) {
			if (Mail_Service_Text::kind((string)$row['filename'], (string)$row['contenttype'], '') !== null) $ids[(int)$row['mailmessageid']] = true;
		}
		return array_keys($ids);
	}

	/**
	 * The attachments of a message that may be checked (PDF or plain text, verified, not too large), each with its check
	 * when one was made of exactly these bytes (and could be made: without a reader then, it may be made again now).
	 * @param int[] $unverified orderings (Mail_Model_Inbox::unverifiedAttachments())
	 */
	public function suitable(array $message, array $unverified): array
	{
		$rows = array_values(array_filter($message['attachments'], static fn(array $row) => !in_array((int)$row['ordering'], $unverified, true) && (int)$row['size'] <= Mail_Service_Text::SIZE
			&& Mail_Service_Text::kind((string)$row['filename'], (string)$row['contenttype'], '') !== null));
		if (!$rows) return [];
		$checks = $this->db->fetchAssoc('SELECT mailattachmentid, id, sha256, status, pages, missing, more, text, checked FROM mailattachmenttext WHERE clientid = ? AND mailattachmentid IN ('
			. implode(',', array_map(static fn(array $row) => (int)$row['id'], $rows)) . ')', [$this->clientId]);
		// A check made while the server had no PDF reader is offered again once it has one.
		$reader = Mail_Service_Text::reader() !== null;
		return array_map(static function (array $row) use ($checks, $reader): array {
			$check = $checks[$row['id']] ?? null;
			return $row + ['check' => $check && hash_equals((string)$row['sha256'], (string)$check['sha256']) && !($reader && $check['status'] === 'unavailable') ? $check : null];
		}, $rows);
	}

	/**
	 * Reads an attachment the user may download and keeps its text; a check of the same bytes is replaced.
	 * @return array the check (status: Mail_Service_Text::extract())
	 * @throws RuntimeException as Mail_Model_Inbox::attachment()
	 */
	public function check(int $attachmentId): array
	{
		$file = (new Mail_Model_Inbox($this->db))->attachment($attachmentId);
		$row = $this->db->fetchRow('SELECT id, contenttype, sha256 FROM mailattachment WHERE clientid = ? AND id = ?', [$this->clientId, $attachmentId]);
		$kind = Mail_Service_Text::kind($file['filename'], (string)$row['contenttype'], $file['content']);
		$text = $kind === null ? ['status' => 'unsupported', 'pages' => [], 'missing' => [], 'more' => false] : Mail_Service_Text::extract($kind, $file['content']);
		$values = ['sha256' => hash('sha256', $file['content']), 'status' => $text['status'], 'pages' => count($text['pages']), 'missing' => $text['missing'] ? implode(',', $text['missing']) : null,
			'more' => (int)$text['more'], 'text' => $text['pages'] ? implode("\f", $text['pages']) : null, 'checked' => gmdate('Y-m-d H:i:s'), 'checkedby' => $this->userId];
		$this->db->query('INSERT INTO mailattachmenttext (clientid, mailattachmentid, sha256, status, pages, missing, more, text, checked, checkedby) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
			. ' ON DUPLICATE KEY UPDATE sha256 = VALUES(sha256), status = VALUES(status), pages = VALUES(pages), missing = VALUES(missing), more = VALUES(more), text = VALUES(text), checked = VALUES(checked), checkedby = VALUES(checkedby)',
			array_merge([$this->clientId, $attachmentId], array_values($values)));
		return $values + ['id' => (int)$this->db->fetchOne('SELECT id FROM mailattachmenttext WHERE mailattachmentid = ?', [$attachmentId])];
	}

	/**
	 * Readable checks of the attachments of messages (their bytes unchanged since), newest message first.
	 * @param int[] $messageIds
	 * @return array<int, array[]> message id => checks with id, attachment, filename, sha256, status, text
	 */
	public function texts(array $messageIds): array
	{
		if (!$messageIds) return [];
		$texts = [];
		foreach ($this->db->fetchAll("SELECT t.id, t.mailattachmentid AS attachment, a.mailmessageid, a.filename, t.sha256, t.status, t.pages, t.missing, t.more, t.text FROM mailattachmenttext t"
			. ' JOIN mailattachment a ON a.id = t.mailattachmentid AND a.clientid = t.clientid AND a.sha256 = t.sha256'
			. " WHERE t.clientid = ? AND t.status IN ('ok', 'partial') AND a.mailmessageid IN (" . implode(',', array_map('intval', $messageIds)) . ') ORDER BY a.mailmessageid DESC, a.ordering', [$this->clientId]) as $row) {
			$texts[(int)$row['mailmessageid']][] = $row;
		}
		return $texts;
	}

	/** A check's text with its page numbers, as passed along and shown. */
	public static function paged(array $check, int $limit): string
	{
		$pages = explode("\f", (string)$check['text']);
		$text = '';
		foreach ($pages as $index => $page) if (trim($page) !== '') $text .= (count($pages) > 1 ? '[Seite ' . ($index + 1) . "]\n" : '') . $page . "\n";
		return mb_substr(trim($text), 0, $limit, 'UTF-8');
	}

	/**
	 * The part of a check's text passed along: up to EXCERPT characters around the first item number (else product name)
	 * of $terms, else from its beginning (Mail_Service_Knowledge::around()).
	 * @param array{items: string[], products: string[]} $terms
	 * @return array{text: string, cut: bool}
	 */
	public static function excerpt(array $check, array $terms): array
	{
		return Mail_Service_Knowledge::around(self::paged($check, self::TERMS), $terms['items'] ?: $terms['products'], self::EXCERPT);
	}

	/** Where a check has no text: pages without text, and whether pages beyond the limit were not read. @return array{pages: int[], more: bool} */
	public static function gaps(array $check): array
	{
		return ['pages' => array_map('intval', array_filter(explode(',', (string)($check['missing'] ?? '')), 'strlen')), 'more' => (bool)(int)($check['more'] ?? 0)];
	}

	/** The tenant's release of checked attachment text for suggestions. @return array{on: bool, revision: int} */
	public static function released(Zend_Db_Adapter_Abstract $db, int $clientId): array
	{
		$row = $db->fetchRow('SELECT attachments, revision FROM mailaisource WHERE clientid = ?', [$clientId]);
		return ['on' => (bool)(int)($row['attachments'] ?? 0), 'revision' => (int)($row['revision'] ?? 0)];
	}

	/**
	 * Sets the release on top of the revision the form showed; logged in the access log of the AI page.
	 * @throws DomainException ADMIN_AI_SOURCES_CONFLICT for a stale form
	 * @return bool whether it changed
	 */
	public static function release(Zend_Db_Adapter_Abstract $db, int $clientId, int $userId, int $revision, bool $on): bool
	{
		$now = gmdate('Y-m-d H:i:s');
		$db->beginTransaction();
		try {
			$db->query('INSERT IGNORE INTO mailaisource (clientid, attachments, revision, modified, modifiedby) VALUES (?, 0, 0, ?, ?)', [$clientId, $now, $userId]);
			$row = $db->fetchRow('SELECT attachments, revision FROM mailaisource WHERE clientid = ? FOR UPDATE', [$clientId]);
			if ((int)$row['revision'] !== $revision) throw new DomainException('ADMIN_AI_SOURCES_CONFLICT');
			if ((bool)(int)$row['attachments'] === $on) { $db->commit(); return false; }
			$db->update('mailaisource', ['attachments' => (int)$on, 'revision' => new Zend_Db_Expr('revision + 1'), 'modified' => $now, 'modifiedby' => $userId], ['clientid = ?' => $clientId]);
			$db->insert('mailaiaccesslog', ['clientid' => $clientId, 'action' => $on ? 'attachments_on' : 'attachments_off', 'actor' => $userId, 'created' => $now]);
			$db->commit();
		} catch (Throwable $exception) {
			if ($db->getConnection()->inTransaction()) $db->rollBack();
			throw $exception;
		}
		return true;
	}
}
