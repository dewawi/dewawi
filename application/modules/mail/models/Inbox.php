<?php

// Every read is limited to the selected tenant and to mailboxes the current user is an explicit member of, and in shared
// mailboxes to the INBOX and the folders an administrator released (visible()). Administrator status, module ACL
// defaults and parent/child tenant sharing grant no mailbox access. Lists show one folder: by default the INBOX.
// Read state: each user has an own read state per message. In a personal IMAP mailbox the owner's explicit changes are
// also registered, in the same statement, for the worker to write to the server (Mail_Service_Sync); shared mailboxes
// and messages without a current server location change nothing on the server.
class Mail_Model_Inbox
{
	public const PAGE_SIZE = 50;
	public const QUERY_LENGTH = 200;
	private const WORDS = 8;
	// InnoDB indexes words of 3 to 84 characters and skips its default stopwords; required ("+") stopwords would match nothing.
	private const STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or',
		'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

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

	// A read state change of this user that the worker writes to the server: own personal mailbox, current server location.
	private function writable(): string
	{
		return $this->db->quoteInto("IF(b.type = 'personal' AND b.owneruserid = ? AND b.imaphost IS NOT NULL AND m.folder IS NOT NULL AND m.uidvalidity IS NOT NULL AND m.uid IS NOT NULL"
			. " AND m.serverremoved IS NULL, 'pending', NULL)", $this->userId);
	}

	// Insert or update the read state; a registered server change counts a new revision and starts its attempts anew.
	private const UPSERT = ' ON DUPLICATE KEY UPDATE mailmessageuser.serverrevision = mailmessageuser.serverrevision + (VALUES(serverstate) IS NOT NULL),'
		. ' mailmessageuser.serverattempts = IF(VALUES(serverstate) IS NULL, mailmessageuser.serverattempts, 0), mailmessageuser.serverstate = COALESCE(VALUES(serverstate), mailmessageuser.serverstate),'
		. ' mailmessageuser.seen = VALUES(seen), mailmessageuser.modified = VALUES(modified)';

	// Messages of a member mailbox this user may read: every folder of a personal mailbox (the owner is its only member);
	// in a shared mailbox the INBOX, imported files and the folders an administrator released.
	private function visible(): string
	{
		return "(b.type = 'personal' OR m.folder IS NULL OR m.folder = 'INBOX' OR EXISTS (SELECT 1 FROM mailfolder vf WHERE vf.clientid = m.clientid AND vf.mailboxid = m.mailboxid"
			. ' AND vf.name = m.folder AND vf.syncenabled = 1))';
	}

	/** Unread messages of this user per mailbox and folder (null: imported files, shown with the INBOX). @return array<int, array<string, int>> */
	private function unread(): array
	{
		$rows = $this->db->fetchAll($this->db->select()->from(['m' => 'mailmessage'], ['mailboxid', 'folder', 'unread' => new Zend_Db_Expr('COUNT(*)')])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where('m.serverremoved IS NULL')
			->where('COALESCE(r.seen, m.seenatimport) = 0')->where($this->visible())->group(['m.mailboxid', 'm.folder']));
		$counts = [];
		foreach ($rows as $row) {
			$folder = $row['folder'] ?? Mail_Service_Folders::INBOX;
			$counts[(int)$row['mailboxid']][$folder] = ($counts[(int)$row['mailboxid']][$folder] ?? 0) + (int)$row['unread'];
		}
		return $counts;
	}

	/**
	 * Member mailboxes with sync state for the status banner, the number of unread messages of this user in the INBOX and
	 * the read state changes of this user the server refused.
	 */
	public function mailboxes(): array
	{
		$counts = array_map(static fn(array $folders) => $folders[Mail_Service_Folders::INBOX] ?? 0, $this->unread());
		$refused = $this->db->fetchPairs('SELECT m.mailboxid, COUNT(*) FROM mailmessageuser r JOIN mailmessage m ON m.clientid = r.clientid AND m.id = r.mailmessageid'
			. ' WHERE r.clientid = ? AND r.serverstate = \'rejected\' AND r.userid = ? GROUP BY m.mailboxid', [$this->clientId, $this->userId]);
		$rows = $this->db->fetchAll($this->mailboxSelect()->columns(['b.type', 'b.owneruserid', 'b.imaphost', 'b.syncenabled', 'b.syncblocked', 'b.syncstatus', 'b.failures', 'b.lastsuccess'])
			->joinLeft(['f' => 'mailfolder'], $this->db->quoteInto('f.clientid = b.clientid AND f.mailboxid = b.id AND f.name = ?', Mail_Service_Sync::FOLDER), ['servercount', 'pendingcount'])
			->order(['b.name', 'b.id']));
		foreach ($rows as &$row) $row += ['unread' => (int)($counts[$row['id']] ?? 0), 'refused' => (int)($refused[$row['id']] ?? 0)];
		return $rows;
	}

	/**
	 * Folders this user may open, by mailbox, with retrieval state and unread messages. Personal mailboxes show every listed
	 * folder (also those not retrieved, which can be requested); shared mailboxes the INBOX and released folders. Folders
	 * no longer on the server stay while messages are stored for them. @return array<int, list<array>>
	 */
	public function folders(array $mailboxes): array
	{
		if (!$mailboxes) return [];
		$byId = array_column($mailboxes, null, 'id');
		$rows = $this->db->fetchAll('SELECT f.id, f.mailboxid, f.name, f.pathdelimiter, f.role, f.specialuse, f.selectable, f.subscribed, f.syncenabled, f.syncrequested, f.syncstatus, f.failures,'
			. ' f.lastsync, f.fullsync, f.servercount, f.pendingcount, f.serverremoved FROM mailfolder f JOIN mailbox b ON b.clientid = f.clientid AND b.id = f.mailboxid'
			. ' WHERE f.clientid = ? AND f.mailboxid IN (' . implode(',', array_map('intval', array_keys($byId))) . ')'
			. " AND (f.name = 'INBOX' OR b.type = 'personal' OR f.syncenabled = 1)"
			. ' AND (f.serverremoved IS NULL OR EXISTS (SELECT 1 FROM mailmessage m WHERE m.clientid = f.clientid AND m.mailboxid = f.mailboxid AND m.folder = f.name)) ORDER BY f.id', [$this->clientId]);
		$unread = $this->unread();
		$folders = [];
		foreach ($rows as $row) {
			$mailbox = $byId[(int)$row['mailboxid']];
			$folders[(int)$row['mailboxid']][] = $row + ['unread' => (int)($unread[(int)$row['mailboxid']][$row['name']] ?? 0), 'state' => Mail_Service_Folders::state($mailbox, $row)];
		}
		// A mailbox without a recorded folder yet (imported files only, or before the first retrieval) shows its INBOX.
		foreach ($byId as $id => $mailbox) $folders[$id] ??= [['id' => null, 'mailboxid' => $id, 'name' => Mail_Service_Folders::INBOX, 'pathdelimiter' => null, 'role' => 'inbox', 'specialuse' => 0,
			'selectable' => 1, 'serverremoved' => null, 'unread' => (int)($unread[$id][Mail_Service_Folders::INBOX] ?? 0), 'state' => 'ok']];
		return $folders;
	}

	/** One folder this user may open; missing, foreign and unreleased folders are indistinguishable (404). */
	public function folder(int $id): array
	{
		$row = $this->db->fetchRow($this->mailboxSelect()->columns(['type', 'syncstatus'])->join(['f' => 'mailfolder'], 'f.clientid = b.clientid AND f.mailboxid = b.id', ['folderid' => 'id', 'folder' => 'name', 'role', 'selectable',
			'serverremoved', 'syncenabled']) ->where('f.id = ?', $id)->where("f.name = 'INBOX' OR b.type = 'personal' OR f.syncenabled = 1"));
		if (!$row || !(int)$row['selectable']) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $row;
	}

	/**
	 * Normalized list filter from request values; invalid values are ignored.
	 * @return array{q: string, unread: bool, attachments: bool, removed: bool, from: ?string, to: ?string}
	 */
	public static function filter(array $input): array
	{
		$date = static function ($value): ?string {
			$date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
			return $date && $date->format('Y-m-d') === $value ? $value : null;
		};
		$query = is_string($input['q'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $input['q']) ?? '') : '';
		return ['q' => mb_substr($query, 0, self::QUERY_LENGTH, 'UTF-8'), 'unread' => ($input['unread'] ?? '') === '1', 'attachments' => ($input['attachments'] ?? '') === '1',
			'removed' => ($input['removed'] ?? '') === '1', 'from' => $date($input['from'] ?? null), 'to' => $date($input['to'] ?? null)];
	}

	// Messages of one folder (from folder()), otherwise of the INBOX of the member mailboxes or of one mailbox, narrowed by the
	// filter; tenant, membership and folder visibility come first.
	private function scoped(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): Zend_Db_Select
	{
		if ($folder !== null) $mailboxId = (int)$folder['id'];
		elseif ($mailboxId !== null && !$this->db->fetchOne($this->mailboxSelect()->where('b.id = ?', $mailboxId))) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$filter += self::filter([]);
		$select = $this->db->select()->from(['m' => 'mailmessage'], [])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where($this->visible());
		if ($mailboxId !== null) $select->where('m.mailboxid = ?', $mailboxId);
		$name = $folder['folder'] ?? Mail_Service_Folders::INBOX;
		// Imported files have no folder and belong to the INBOX list.
		$select->where($name === Mail_Service_Folders::INBOX ? '(m.folder = ? OR m.folder IS NULL)' : 'm.folder = ?', $name);
		// A folder no longer on the server only holds messages marked as removed.
		if (!$filter['removed'] && ($folder['serverremoved'] ?? null) === null) $select->where('m.serverremoved IS NULL');
		if ($filter['unread']) $select->where('COALESCE(r.seen, m.seenatimport) = 0');
		if ($filter['attachments']) $select->where('m.attachmentcount > 0');
		// Dates are days in the tenant time zone; stored times are UTC.
		$utc = static fn(string $day, int $days = 0) => (new DateTimeImmutable($day . ' 00:00:00', $zone))->modify('+' . $days . ' day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		if ($filter['from'] !== null) $select->where('m.receivedutc >= ?', $utc($filter['from']));
		if ($filter['to'] !== null) $select->where('m.receivedutc < ?', $utc($filter['to'], 1));
		if ($filter['q'] !== '') $this->search($select, $filter['q']);
		return $select;
	}

	/**
	 * Words of at least three characters use the full-text index (all words required, prefix match). Queries of only
	 * short words or stopwords fall back to an escaped substring match on subject and sender, which stays bounded by
	 * the tenant and membership conditions applied first.
	 */
	private function search(Zend_Db_Select $select, string $query): void
	{
		$words = [];
		foreach (preg_split('/[^\p{L}\p{N}_]+/u', mb_strtolower($query, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
			$length = mb_strlen($word, 'UTF-8');
			if ($length >= 3 && $length <= 84 && !in_array($word, self::STOPWORDS, true)) $words[$word] = '+' . $word . '*';
		}
		if ($words) {
			$select->where('MATCH(m.subject, m.fromname, m.fromaddress, m.searchtext) AGAINST (? IN BOOLEAN MODE)', implode(' ', array_slice($words, 0, self::WORDS)));
			return;
		}
		$like = '%' . addcslashes($query, '\\%_') . '%';
		$select->where('(m.subject LIKE ? OR m.fromname LIKE ? OR m.fromaddress LIKE ?)', $like);
	}

	public function messages(?int $mailboxId, int $page, array $filter = [], ?DateTimeZone $zone = null, ?array $folder = null): array
	{
		$select = $this->scoped($mailboxId, $folder, $filter, $zone ?? new DateTimeZone('UTC'));
		$total = (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		$pages = max(1, (int)ceil($total / self::PAGE_SIZE));
		$page = min(max(1, $page), $pages);
		$rows = $this->db->fetchAll($select->columns(['m.id', 'm.mailboxid', 'm.fromname', 'm.fromaddress', 'm.recipients', 'm.subject', 'm.receivedutc', 'm.attachmentcount', 'm.parsestatus', 'm.serverremoved',
			'mailbox' => 'b.name', 'seen' => new Zend_Db_Expr('COALESCE(r.seen, m.seenatimport)')])
			->order(['m.receivedutc DESC', 'm.id DESC'])->limit(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE));
		foreach ($rows as &$row) $row['recipients'] = $row['recipients'] !== null ? (array)json_decode($row['recipients'], true) : [];
		return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
	}

	/** Read state of this user for one message; only for messages the user may read. */
	public function mark(int $id, bool $seen): void
	{
		$this->message($id);
		$this->db->query('INSERT INTO mailmessageuser (clientid, mailmessageid, userid, seen, modified, serverstate, serverrevision) SELECT m.clientid, m.id, ?, ?, ?, ' . $this->writable() . ', 1'
			. ' FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid WHERE m.clientid = ? AND m.id = ?' . self::UPSERT,
			[$this->userId, $seen ? 1 : 0, gmdate('Y-m-d H:i:s'), $this->clientId, $id]);
	}

	/** Marks every unread message matching the list filter as read for this user. @return int number of messages */
	public function markAll(?int $mailboxId, array $filter, DateTimeZone $zone, ?array $folder = null): int
	{
		$select = $this->scoped($mailboxId, $folder, ['unread' => true] + $filter, $zone);
		$count = (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		if ($count === 0) return 0;
		$select->columns(['m.clientid', 'm.id', 'userid' => new Zend_Db_Expr((string)$this->userId), 'seen' => new Zend_Db_Expr('1'), 'modified' => new Zend_Db_Expr($this->db->quote(gmdate('Y-m-d H:i:s'))),
			'serverstate' => new Zend_Db_Expr($this->writable()), 'serverrevision' => new Zend_Db_Expr('1')]);
		$this->db->query('INSERT INTO mailmessageuser (clientid, mailmessageid, userid, seen, modified, serverstate, serverrevision) ' . $select->assemble() . self::UPSERT);
		return $count;
	}

	// Missing and foreign messages are indistinguishable to the caller.
	public function message(int $id): array
	{
		$row = $this->db->fetchRow($this->db->select()->from(['m' => 'mailmessage'])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', ['mailbox' => 'name', 'mailboxaddress' => 'address'])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->joinLeft(['f' => 'mailfolder'], 'f.clientid = m.clientid AND f.mailboxid = m.mailboxid AND f.name = m.folder', ['folderid' => 'id', 'folderrole' => 'role', 'folderspecialuse' => 'specialuse', 'folderdelimiter' => 'pathdelimiter'])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), ['seen' => new Zend_Db_Expr('COALESCE(r.seen, m.seenatimport)'), 'serverstate'])
			->where('m.id = ?', $id)->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where($this->visible()));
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
