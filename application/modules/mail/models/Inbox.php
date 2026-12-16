<?php

// Every read is limited to the selected tenant and to mailboxes the current user is an explicit member of, and in shared
// mailboxes to the INBOX and the folders an administrator released (visible()). Administrator status, module ACL
// defaults and parent/child tenant sharing grant no mailbox access. Lists show one folder: by default the INBOX.
// Read state: each user has an own read state per message. In a personal IMAP mailbox the owner's explicit changes are
// also registered, in the same statement, for the worker to write to the server (Mail_Service_Sync); shared mailboxes
// and messages without a current server location change nothing on the server.
// Shared processing (shared mailboxes only): one common state per message (workstate: none, open, progress, done) with the
// employee responsible. Members read; members with the edit permission (mailboxuser.canwork) change it, see work().
class Mail_Model_Inbox
{
	public const PAGE_SIZE = 50;
	public const QUERY_LENGTH = 200;
	public const WORK_FILTERS = ['open', 'mine', 'done', 'none'];
	public const WORK_ACTIONS = ['take', 'done', 'reopen', 'release', 'assign'];
	private const WORDS = 8;
	public const THREAD_LIMIT = 50;
	private const THREAD_ROUNDS = 5;
	// InnoDB indexes words of 3 to 84 characters and skips its default stopwords; required ("+") stopwords would match nothing.
	private const STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or',
		'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;
	private ?array $requests = null;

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
	 * Requests of shared mailboxes per mailbox and folder: open ones and those this user is working on. Copies no longer on
	 * the server count, as an open request stays to be done when another client moved or deleted it there.
	 * @return array<int, array<string, array{open: int, mine: int}>>
	 */
	private function requests(): array
	{
		if ($this->requests !== null) return $this->requests;
		$rows = $this->db->fetchAll($this->db->select()->from(['m' => 'mailmessage'], ['mailboxid', 'folder', 'open' => new Zend_Db_Expr("SUM(m.workstate = 'open')"),
				'mine' => new Zend_Db_Expr($this->db->quoteInto("SUM(m.workstate = 'progress' AND m.workuserid = ?)", $this->userId))])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where("b.type = 'shared'")
			->where("m.workstate IN ('open', 'progress')")->where($this->visible())->group(['m.mailboxid', 'm.folder']));
		$this->requests = [];
		foreach ($rows as $row) {
			$folder = $row['folder'] ?? Mail_Service_Folders::INBOX;
			$count = $this->requests[(int)$row['mailboxid']][$folder] ?? ['open' => 0, 'mine' => 0];
			$this->requests[(int)$row['mailboxid']][$folder] = ['open' => $count['open'] + (int)$row['open'], 'mine' => $count['mine'] + (int)$row['mine']];
		}
		return $this->requests;
	}

	/**
	 * Member mailboxes with sync state for the status banner, the number of unread messages of this user in the INBOX, the
	 * read state changes of this user the server refused and the edit permission of this user (shared mailboxes).
	 */
	public function mailboxes(): array
	{
		$counts = array_map(static fn(array $folders) => $folders[Mail_Service_Folders::INBOX] ?? 0, $this->unread());
		$refused = $this->db->fetchPairs('SELECT m.mailboxid, COUNT(*) FROM mailmessageuser r JOIN mailmessage m ON m.clientid = r.clientid AND m.id = r.mailmessageid'
			. ' WHERE r.clientid = ? AND r.serverstate = \'rejected\' AND r.userid = ? GROUP BY m.mailboxid', [$this->clientId, $this->userId]);
		$rows = $this->db->fetchAll($this->mailboxSelect()->columns(['b.type', 'b.owneruserid', 'b.imaphost', 'b.syncenabled', 'b.syncblocked', 'b.syncstatus', 'b.failures', 'b.lastsuccess', 'b.aimode', 'canwork' => 'mu.canwork'])
			->joinLeft(['f' => 'mailfolder'], $this->db->quoteInto('f.clientid = b.clientid AND f.mailboxid = b.id AND f.name = ?', Mail_Service_Sync::FOLDER), ['servercount', 'pendingcount'])
			// A further personal sender without IMAP connection (Mail_Service_Mailbox::createSender()) has no messages to read.
			->where("NOT (b.type = 'personal' AND b.imaphost IS NULL AND b.sendmode IS NOT NULL)")
			->order(['b.name', 'b.id']));
		foreach ($rows as &$row) $row += ['unread' => (int)($counts[$row['id']] ?? 0), 'refused' => (int)($refused[$row['id']] ?? 0)];
		return $rows;
	}

	/**
	 * Folders this user may open, by mailbox, with retrieval state, unread messages and requests (open, own in progress). Personal mailboxes show every listed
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
		$requests = $this->requests();
		$folders = [];
		foreach ($rows as $row) {
			$mailbox = $byId[(int)$row['mailboxid']];
			$folders[(int)$row['mailboxid']][] = $row + ['unread' => (int)($unread[(int)$row['mailboxid']][$row['name']] ?? 0), 'state' => Mail_Service_Folders::state($mailbox, $row),
				'open' => $requests[(int)$row['mailboxid']][$row['name']]['open'] ?? 0, 'mine' => $requests[(int)$row['mailboxid']][$row['name']]['mine'] ?? 0];
		}
		// A mailbox without a recorded folder yet (imported files only, or before the first retrieval) shows its INBOX.
		foreach ($byId as $id => $mailbox) $folders[$id] ??= [['id' => null, 'mailboxid' => $id, 'name' => Mail_Service_Folders::INBOX, 'pathdelimiter' => null, 'role' => 'inbox', 'specialuse' => 0,
			'selectable' => 1, 'serverremoved' => null, 'unread' => (int)($unread[$id][Mail_Service_Folders::INBOX] ?? 0), 'state' => 'ok',
			'open' => $requests[$id][Mail_Service_Folders::INBOX]['open'] ?? 0, 'mine' => $requests[$id][Mail_Service_Folders::INBOX]['mine'] ?? 0]];
		return $folders;
	}

	/** Whether this user is a member of the mailbox (of the selected tenant, not removed). */
	public function member(int $mailboxId): bool
	{
		return (bool)$this->db->fetchOne($this->mailboxSelect()->where('b.id = ?', $mailboxId));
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
	 * Normalized list filter from request values; invalid values are ignored. work: messages of shared mailboxes that are
	 * open, in progress by this user (mine), done or without a processing state (none); empty for all messages.
	 * aiurgent, aireply, aicategory: messages with an AI hint that is urgent, needs a reply or has this category.
	 * @return array{q: string, unread: bool, attachments: bool, removed: bool, from: ?string, to: ?string, work: string, aiurgent: bool, aireply: bool, aicategory: string}
	 */
	public static function filter(array $input): array
	{
		$date = static function ($value): ?string {
			$date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
			return $date && $date->format('Y-m-d') === $value ? $value : null;
		};
		$query = is_string($input['q'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $input['q']) ?? '') : '';
		return ['q' => mb_substr($query, 0, self::QUERY_LENGTH, 'UTF-8'), 'unread' => ($input['unread'] ?? '') === '1', 'attachments' => ($input['attachments'] ?? '') === '1',
			'removed' => ($input['removed'] ?? '') === '1', 'from' => $date($input['from'] ?? null), 'to' => $date($input['to'] ?? null),
			'work' => in_array($input['work'] ?? '', self::WORK_FILTERS, true) ? $input['work'] : '', 'aiurgent' => ($input['aiurgent'] ?? '') === '1', 'aireply' => ($input['aireply'] ?? '') === '1',
			'aicategory' => in_array($input['aicategory'] ?? '', Mail_Service_Ai::CATEGORIES, true) ? $input['aicategory'] : ''];
	}

	/** Whether request values name an AI filter that filter() would ignore; such a list must not be marked as read whole. */
	public static function invalidAiFilter(array $input): bool
	{
		$filter = self::filter($input);
		foreach (['aiurgent', 'aireply', 'aicategory'] as $name) if (($input[$name] ?? '') !== '' && in_array($filter[$name], [false, ''], true)) return true;
		return false;
	}

	// Messages of one folder (from folder()), otherwise of the INBOX of the member mailboxes or of one mailbox, narrowed by the
	// filter; tenant, membership and folder visibility come first.
	private function scoped(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): Zend_Db_Select
	{
		if ($folder !== null) $mailboxId = (int)$folder['id'];
		elseif ($mailboxId !== null && !$this->member($mailboxId)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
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
		// A folder no longer on the server only holds messages marked as removed. Open requests and own ones in progress are
		// listed also when they left the server, so they can still be done.
		$pending = in_array($filter['work'], ['open', 'mine'], true);
		if (!$filter['removed'] && !$pending && ($folder['serverremoved'] ?? null) === null) $select->where('m.serverremoved IS NULL');
		if ($filter['work'] === 'none') $select->where("b.type = 'shared'")->where('m.workstate IS NULL');
		elseif ($filter['work'] !== '') $select->where("b.type = 'shared'")->where('m.workstate = ?', $filter['work'] === 'mine' ? 'progress' : $filter['work']);
		if ($filter['work'] === 'mine') $select->where('m.workuserid = ?', $this->userId);
		if ($filter['unread']) $select->where('COALESCE(r.seen, m.seenatimport) = 0');
		if ($filter['attachments']) $select->where('m.attachmentcount > 0');
		// Dates are days in the tenant time zone; stored times are UTC.
		$utc = static fn(string $day, int $days = 0) => (new DateTimeImmutable($day . ' 00:00:00', $zone))->modify('+' . $days . ' day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		if ($filter['from'] !== null) $select->where('m.receivedutc >= ?', $utc($filter['from']));
		if ($filter['to'] !== null) $select->where('m.receivedutc < ?', $utc($filter['to'], 1));
		if ($filter['q'] !== '') $this->search($select, $filter['q']);
		// AI filters only narrow: results of shared mailboxes whose hints are shown; none when the tenant is not enabled.
		if ($filter['aiurgent'] || $filter['aireply'] || $filter['aicategory'] !== '') {
			if (!Mail_Service_Ai::enabled($this->clientId)) $select->where('0 = 1');
			$select->join(['ai' => 'mailai'], "ai.clientid = m.clientid AND ai.mailboxid = m.mailboxid AND ai.mailmessageid = m.id AND ai.state = 'done'", [])
				->where("b.type = 'shared'")->where("b.aimode <> 'off'");
			if ($filter['aiurgent']) $select->where("ai.priority = 'dringend'");
			if ($filter['aireply']) $select->where("ai.reply = 'ja'");
			if ($filter['aicategory'] !== '') $select->where('ai.category = ?', $filter['aicategory']);
		}
		return $select;
	}

	/**
	 * Words of at least three characters use the full-text index (all words required, prefix match). Queries of only
	 * short words or stopwords fall back to an escaped substring match on subject and sender, which stays bounded by
	 * the tenant and membership conditions applied first.
	 */
	public static function search(Zend_Db_Select $select, string $query): void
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
		$rows = $this->db->fetchAll($this->worker($select->columns(['m.id', 'm.mailboxid', 'm.fromname', 'm.fromaddress', 'm.recipients', 'm.subject', 'm.receivedutc', 'm.attachmentcount', 'm.parsestatus',
			'm.serverremoved', 'm.workstate', 'm.workuserid', 'mailbox' => 'b.name', 'mailboxtype' => 'b.type', 'aimode' => 'b.aimode', 'seen' => new Zend_Db_Expr('COALESCE(r.seen, m.seenatimport)')]))
			// Messages without a state: the latest stored in DEWAWI first, so one retrieved late with an old server date is found.
			->order(($filter['work'] ?? '') === 'none' ? ['m.id DESC'] : ['m.receivedutc DESC', 'm.id DESC'])->limit(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE));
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

	// Name of the employee responsible and whether that employee may still work on the request (active member with the
	// edit permission); kept when not, so the request shows who had it.
	private function worker(Zend_Db_Select $select): Zend_Db_Select
	{
		return $select->joinLeft(['wu' => 'user'], 'wu.id = m.workuserid AND wu.clientid = m.clientid', ['workname' => 'name'])
			->joinLeft(['wmu' => 'mailboxuser'], 'wmu.clientid = m.clientid AND wmu.mailboxid = m.mailboxid AND wmu.userid = m.workuserid AND wmu.canwork = 1',
				['workavailable' => new Zend_Db_Expr('(wmu.userid IS NOT NULL AND wu.activated = 1 AND wu.deleted = 0)')]);
	}

	// Missing and foreign messages are indistinguishable to the caller.
	public function message(int $id): array
	{
		$row = $this->db->fetchRow($this->worker($this->db->select()->from(['m' => 'mailmessage'])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', ['mailbox' => 'name', 'mailboxaddress' => 'address', 'mailboxtype' => 'type', 'aimode'])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', ['canwork'])
			->joinLeft(['wb' => 'user'], 'wb.id = m.workby AND wb.clientid = m.clientid', ['workbyname' => 'name']))
			->joinLeft(['f' => 'mailfolder'], 'f.clientid = m.clientid AND f.mailboxid = m.mailboxid AND f.name = m.folder', ['folderid' => 'id', 'folderrole' => 'role', 'folderspecialuse' => 'specialuse', 'folderdelimiter' => 'pathdelimiter'])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), ['seen' => new Zend_Db_Expr('COALESCE(r.seen, m.seenatimport)'), 'serverstate'])
			->where('m.id = ?', $id)->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where($this->visible()));
		if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$row['canwork'] = $row['mailboxtype'] === 'shared' && (int)$row['canwork'];
		foreach (['replyto', 'recipients', 'cc'] as $field) $row[$field] = $row[$field] !== null ? (array)json_decode($row[$field], true) : [];
		$row['attachments'] = $this->db->fetchAll('SELECT id, ordering, filename, contenttype, disposition, size, sha256 FROM mailattachment WHERE clientid = ? AND mailmessageid = ? ORDER BY ordering', [$this->clientId, $id]);
		return $this->readable($row);
	}

	/**
	 * Text and HTML as shown, quoted and forwarded. Before the parser read the main type of a part apart from its "type"
	 * parameter, a multipart/related part (HTML with embedded images) was stored whole as HTML: boundaries, part headers
	 * and encoded content. Such a message is read again from its verified original, without changing what is stored;
	 * when that is unavailable, its text alternative is shown.
	 */
	public static function readable(array $row): array
	{
		if ($row['bodyhtml'] === null || !preg_match('/^--[^\s]{1,200}\R(?:[^\r\n]{1,998}\R){0,30}?content-type:[ \t]*[a-z]+\//mi', $row['bodyhtml'])) return $row;
		try {
			$parsed = DEEC_Mail_Parser::parse(self::original($row));
			if ($parsed['html'] === $row['bodyhtml']) return $row;
			return ['bodytext' => $parsed['text'], 'bodyhtml' => $parsed['html']] + $row;
		} catch (RuntimeException | InvalidArgumentException $exception) { return ['bodyhtml' => null] + $row; }
	}

	/**
	 * Visible messages of the conversation of a message, oldest first, found through Message-ID, In-Reply-To and
	 * References. Only visible messages are read and followed, so hidden ones neither appear nor lead further; every
	 * message is visited once (cycles, copies in several folders) and the search ends after a few rounds and THREAD_LIMIT.
	 */
	public function thread(array $message): array
	{
		$mailboxes = array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id')));
		$found = [(int)$message['id'] => $message];
		$queue = [$message];
		for ($round = 0; $round < self::THREAD_ROUNDS && $queue && count($found) < self::THREAD_LIMIT; $round++) {
			$references = $replies = [];
			foreach ($queue as $row) {
				foreach (array_merge([(string)$row['inreplyto']], explode(' ', (string)$row['threadreferences'])) as $reference) if ($reference !== '') $references[$reference] = $reference;
				if ((string)$row['messageid'] !== '') $replies[$row['messageid']] = $row['messageid'];
			}
			$conditions = [];
			if ($references) $conditions[] = $this->db->quoteInto('m.messageid IN (?)', array_values(array_slice($references, 0, 100)));
			if ($replies) $conditions[] = $this->db->quoteInto('m.inreplyto IN (?)', array_values(array_slice($replies, 0, 100)));
			if (!$conditions || !$mailboxes) break;
			$queue = $this->db->fetchAll($this->db->select()->from(['m' => 'mailmessage'], ['id', 'mailboxid', 'messageid', 'inreplyto', 'threadreferences', 'fromname', 'fromaddress', 'subject', 'receivedutc', 'attachmentcount'])
				->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', ['mailbox' => 'name'])
				->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
				->where('m.clientid = ?', $this->clientId)->where('m.mailboxid IN (?)', $mailboxes)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where($this->visible())
				->where('(' . implode(' OR ', $conditions) . ')')->where('m.id NOT IN (?)', array_keys($found))->limit(self::THREAD_LIMIT - count($found)));
			foreach ($queue as $row) $found[(int)$row['id']] = $row;
		}
		if (count($found) === 1) return [];
		uasort($found, fn(array $a, array $b) => [$a['receivedutc'], (int)$a['id']] <=> [$b['receivedutc'], (int)$b['id']]);
		return array_values($found);
	}

	// An active member of the message's mailbox with the edit permission; $user is a user id or a column.
	private function editor(string $user): string
	{
		return 'EXISTS (SELECT 1 FROM mailboxuser e JOIN user eu ON eu.id = e.userid AND eu.clientid = e.clientid AND eu.activated = 1 AND eu.deleted = 0'
			. ' WHERE e.clientid = m.clientid AND e.mailboxid = m.mailboxid AND e.userid = ' . $user . ' AND e.canwork = 1)';
	}

	/**
	 * Changes the shared processing state of a message of a shared mailbox: take (this user becomes responsible), done,
	 * reopen (a done request), release (open again without anybody responsible) or assign to another editor. One
	 * statement checks tenant, membership, edit permission, folder release, the state transition and the revision the
	 * user saw, so two users cannot both take a request and an outdated view never overwrites a newer change. A request of
	 * an active colleague can only be taken over explicitly; finishing, releasing and handing it over belong to the
	 * employee responsible, or to every editor when nobody is or that employee may no longer work on it.
	 * @throws RuntimeException 404 (not visible or invalid), 403 (no edit permission), 409 (changed meanwhile or not possible now)
	 */
	public function work(int $id, string $action, int $revision, ?int $target = null): void
	{
		if (!in_array($action, self::WORK_ACTIONS, true) || ($action === 'assign') !== ($target !== null)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$me = (string)$this->userId;
		$free = "(m.workstate IS NULL OR m.workstate = 'open' OR (m.workstate = 'progress' AND (m.workuserid = $me OR NOT " . $this->editor('m.workuserid') . ')))';
		[$state, $user, $allowed] = match ($action) {
			'take' => ['progress', $this->userId, "(m.workstate IS NULL OR m.workstate = 'open' OR (m.workstate = 'progress' AND m.workuserid <> $me))"],
			'done' => ['done', $this->userId, $free],
			'reopen' => ['open', null, "m.workstate = 'done'"],
			'release' => ['open', null, "m.workstate = 'progress' AND (m.workuserid = $me OR NOT " . $this->editor('m.workuserid') . ')'],
			'assign' => ['progress', $target, $free . ' AND ' . $this->editor((string)(int)$target) . ' AND NOT (m.workuserid <=> ' . (int)$target . ')'],
		};
		$changed = $this->db->query('UPDATE mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid'
			. ' SET m.workstate = ?, m.workuserid = ?, m.workby = ?, m.workchanged = ?, m.workrevision = m.workrevision + 1'
			. " WHERE m.clientid = ? AND m.id = ? AND m.workrevision = ? AND b.deleted = 0 AND b.type = 'shared' AND " . $this->editor($me) . ' AND ' . $this->visible() . ' AND ' . $allowed,
			[$state, $user, $this->userId, gmdate('Y-m-d H:i:s'), $this->clientId, $id, $revision])->rowCount();
		if ($changed === 1) return;
		$message = $this->message($id);
		if (!$message['canwork']) throw new RuntimeException('MAIL_DENIED', 403);
		throw new RuntimeException('MAIL_WORK_CONFLICT', 409);
	}

	/** Active members with the edit permission of the message's mailbox, for handing a request over; only for its editors. */
	public function editors(array $message): array
	{
		if (!$message['canwork']) return [];
		return $this->db->fetchAll('SELECT u.id, u.name FROM mailboxuser e JOIN user u ON u.id = e.userid AND u.clientid = e.clientid AND u.activated = 1 AND u.deleted = 0'
			. ' WHERE e.clientid = ? AND e.mailboxid = ? AND e.canwork = 1 ORDER BY u.name, u.id', [$this->clientId, (int)$message['mailboxid']]);
	}

	/** Whether a member mailbox shows AI hints, so the list offers their filters. */
	public function aiShown(array $mailboxes): bool
	{
		foreach ($mailboxes as $mailbox) if (Mail_Service_Ai::mode($this->clientId, $mailbox) !== 'off') return true;
		return false;
	}

	/** AI hints of listed messages by id: results of shared mailboxes whose hints are shown. */
	public function hints(array $rows): array
	{
		$ids = array_map('intval', array_column(array_filter($rows, fn(array $row) => Mail_Service_Ai::mode($this->clientId, ['type' => $row['mailboxtype'], 'aimode' => $row['aimode']]) !== 'off'), 'id'));
		if (!$ids) return [];
		return $this->db->fetchAssoc("SELECT mailmessageid, category, priority, reply FROM mailai WHERE clientid = ? AND mailmessageid IN (" . implode(',', $ids) . ") AND state = 'done'", [$this->clientId]);
	}

	/**
	 * AI hint of a message for this user, null when hints are not shown for it: the work item with its result, whether this
	 * user may request a check (editors, messages of the INBOX) and why waiting work is delayed (paused, limit).
	 * @return array{job: ?array, canrequest: bool, delay: ?string}|null
	 */
	public function hint(array $message): ?array
	{
		if (Mail_Service_Ai::mode($this->clientId, ['type' => $message['mailboxtype'], 'aimode' => $message['aimode']]) === 'off') return null;
		$job = $this->db->fetchRow('SELECT state, error, category, priority, reply, summary, nextstep, deadline, truncated, requested, finished FROM mailai WHERE clientid = ? AND mailmessageid = ?',
			[$this->clientId, (int)$message['id']]) ?: null;
		$inbox = $message['folder'] === null || $message['folder'] === Mail_Service_Folders::INBOX;
		if (!$job && !$inbox) return null;
		return ['job' => $job, 'canrequest' => $inbox && $message['canwork'], 'delay' => ($job['state'] ?? null) === 'waiting' ? Mail_Service_AiWorker::delay($this->db, $this->clientId) : null];
	}

	/**
	 * Requests the AI hint of a message of the INBOX (editors of a shared mailbox whose hints are shown). A waiting, running
	 * or finished check stays as it is, so a repeated request costs nothing; a failed one is repeated only with $retry.
	 * @return string requested, pending (already waiting or running), done (result or manual check) or failed (repeat with $retry)
	 * @throws RuntimeException 404 (not visible, hints not shown, other folder), 403 (no edit permission)
	 */
	public function analyse(int $id, bool $retry): string
	{
		$message = $this->message($id);
		$hint = $this->hint($message);
		if (!$hint || ($message['folder'] !== null && $message['folder'] !== Mail_Service_Folders::INBOX)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if (!$hint['canrequest']) throw new RuntimeException('MAIL_DENIED', 403);
		$now = gmdate('Y-m-d H:i:s');
		if ($this->db->query("INSERT IGNORE INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, state, created, requested) VALUES (?, ?, ?, ?, 'manual', ?, 'waiting', ?, ?)",
			[$this->clientId, (int)$message['mailboxid'], $id, $message['rawsha256'], $this->userId, $now, $now])->rowCount()) return 'requested';
		// A new generation: a late result of an earlier attempt is never taken over.
		if ($this->db->query("UPDATE mailai SET state = 'waiting', origin = 'manual', requestedby = ?, rawsha256 = ?, generation = generation + 1, attempts = 0, nextattempt = NULL, error = NULL,"
			. ' requested = ?, started = NULL, finished = NULL WHERE clientid = ? AND mailmessageid = ? AND ' . $this->db->quoteInto('state IN (?)', $retry ? ['failed', 'discarded'] : ['discarded']),
			[$this->userId, $message['rawsha256'], $now, $this->clientId, $id])->rowCount()) return 'requested';
		return match ($this->db->fetchOne('SELECT state FROM mailai WHERE clientid = ? AND mailmessageid = ?', [$this->clientId, $id])) {
			'failed' => 'failed', 'done', 'manual' => 'done', default => 'pending' };
	}

	/** @return array{filename: string, content: string} */
	public function attachment(int $id): array
	{
		$attachment = $this->db->fetchRow('SELECT mailmessageid, ordering, filename, size, sha256 FROM mailattachment WHERE id = ? AND clientid = ?', [$id, $this->clientId]);
		if (!$attachment) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$message = $this->message((int)$attachment['mailmessageid']);
		$part = self::part(DEEC_Mail_Parser::parse($this->original($message), true)['attachments'], $attachment);
		if (!$part) throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404);
		// Bytes that cannot be proven identical to the sent file are never delivered.
		if (!$part['exact']) throw new RuntimeException('MAIL_ATTACHMENT_UNVERIFIED', 409);
		return ['filename' => $attachment['filename'], 'content' => $part['content']];
	}

	/** Orderings of attachments whose original bytes cannot be verified; parses only flagged messages. */
	public function unverifiedAttachments(array $message): array
	{
		if (!$message['attachments'] || !in_array('attachment_unverified', explode(',', (string)$message['parseissues']), true)) return [];
		try { $parts = DEEC_Mail_Parser::parse($this->original($message))['attachments']; }
		catch (Exception $exception) { return array_map('intval', array_column($message['attachments'], 'ordering')); }
		return array_values(array_map(fn(array $stored) => (int)$stored['ordering'], array_filter($message['attachments'], fn(array $stored) => !(self::part($parts, $stored)['exact'] ?? false))));
	}

	/**
	 * The parsed part of the original with the stored bytes (size and SHA-256), at its stored position or, for a message
	 * imported by an earlier parser that counted its parts differently, at another one.
	 */
	private static function part(array $parts, array $stored): ?array
	{
		$found = null;
		foreach ($parts as $part) {
			if ($part['size'] !== (int)$stored['size'] || !hash_equals((string)$stored['sha256'], $part['sha256'])) continue;
			if ($part['ordering'] === (int)$stored['ordering']) return $part;
			$found ??= $part;
		}
		return $found;
	}

	public static function original(array $message): string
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
