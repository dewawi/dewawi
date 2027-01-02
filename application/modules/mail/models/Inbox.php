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
	// Rows per page a device may choose (cookie mail-limit, pageSize()); anything else lists PAGE_SIZE.
	public const PAGE_SIZES = [50, 100, 200];
	// What orders a list (sortKey()): computed values of the open view by their alias (compared in HAVING), stored columns.
	// The first matters (first()): due by people, due by the AI's deadline alone (an obligation of today comes before urgency
	// without a day), urgent, an action whose AI day passed on an earlier day (its outcome is unknown: passed()), a reply.
	// A failure in the words of a message without an AI result (outage()) leads its rank of work or to check (openfront); on
	// the same day an urgent message comes first (openhaste).
	private const SORT_COLUMNS = ['openrank' => 'openrank', 'openai' => 'openai', 'opennone' => 'opennone', 'opendue' => 'opendue', 'sortreceived' => 'm.receivedutc', 'id' => 'm.id',
		'openfirst' => '(CASE openrank WHEN 1 THEN IF(openai = 1, IF(openpast = 1, 4, 2), 1) WHEN 2 THEN 3 ELSE 5 END)',
		'openfront' => '(openrank IN (4, 7) AND opensign = 1)', 'openhaste' => '(opendue IS NOT NULL AND openurgent = 1)'];
	// Ids a move over all pages is bound to: the largest move plus the rows a page may leave out (more never fit a move).
	public const MOVE_IDS = Mail_Service_Move::MAX + self::SHOWN;
	// Mailboxes one move of the list of all inboxes covers at most.
	public const MOVE_PLACES = 20;
	public const QUERY_LENGTH = 200;
	public const WORK_FILTERS = ['open', 'mine', 'done', 'none'];
	public const WORK_ACTIONS = ['take', 'done', 'reopen', 'release', 'assign'];
	// State of the AI check of a message: never checked (or its check was dropped), queued, waiting or running, failed, a
	// result that is not being checked again.
	public const AI_STATES = ['unchecked', 'pending', 'failed', 'manual', 'checked'];
	// Longest text of the sender, recipient and assignment filters.
	public const FIELD_LENGTH = 100;
	// Failures a check of existing messages leaves as they are: the service refused the message itself (requested again
	// only one by one on its page).
	public const BULK_KEPT = ['refused', 'request'];
	// Failures of AI checks by what happened, for people: the service was unavailable or overloaded for a while (checked
	// again, it usually succeeds), its access was refused (administration), its answer was unusable, or it refused the message.
	public const FAILURE_GROUPS = ['service' => ['timeout', 'network', 'tls', 'ratelimit', 'server', 'unclear', 'expired'], 'access' => ['auth'], 'answer' => ['invalid'], 'message' => self::BULK_KEPT];
	// Views of an INBOX list (E4.2): what is open, ranked (due today or overdue, urgent or a deadline named, a reply needed,
	// internal work, waiting for an answer, to check), groups of mass mail to tidy up (newsletters and advertising,
	// automatic notifications, suspected spam), and of these the ones to check (single: tidyDoubt(), never in a move of all).
	public const VIEWS = ['open', 'tidy', 'single'];
	public const OPEN_RANKS = [1 => 'due', 2 => 'urgent', 3 => 'reply', 4 => 'work', 5 => 'waiting', 6 => 'response', 7 => 'check'];
	// The ranks of the actual open tasks (tasks()); waiting (5) and those to review (6, 7) are counted apart.
	public const TASK_RANKS = [1, 2, 3, 4];
	// Badge tone of each open rank wherever a rank is shown outside the inbox (partials/mail-matters.phtml, related information).
	public const OPEN_TONES = ['due' => 'cancelled', 'urgent' => 'warning', 'reply' => 'warning', 'work' => 'info', 'waiting' => 'default', 'response' => 'warning', 'check' => 'check'];
	// Working time of the rank "response" (responseSince()): RESPONSE_HOURS of working time, Monday to Friday between the
	// hours of WORKDAY in the user's time zone, so a message waits about one working day; a fixed rule, no setting.
	public const RESPONSE_HOURS = 8;
	public const WORKDAY = [8, 16];
	public const TIDY_KINDS = ['news', 'auto', 'spam'];
	public const TIDY_GROUPS = 50;
	// Start view of the list: the first open matters (ranks due, urgent, reply) and the latest messages to tidy up.
	public const FIRST = 5;
	public const TIDY_FIRST = 10;
	// The most messages one click checks with the AI (a full page of the default size and the start view's first open matters).
	public const PICKABLE = self::PAGE_SIZE + self::FIRST;
	// The most rows one page shows: the largest page, the first open matters and the latest messages to tidy up.
	public const SHOWN = self::PAGE_SIZES[2] + self::FIRST + self::TIDY_FIRST;
	// Preview of a listed message from its stored text: a line under the subject and a longer text on hover or focus.
	public const PREVIEW_LINE = 160;
	public const PREVIEW = 600;
	// Credentials are looked for where a preview can come from (preview()): the first PREVIEW + PREVIEW_MARGIN visible
	// characters of the own text (a greeting taken off moves it by less) and PREVIEW_MARGIN characters beyond, more than any
	// window of Mail_Service_Ai::secret() reaches. A long text is not read to its end for each row of a list (VM-111).
	public const PREVIEW_MARGIN = 200;
	// Marks of a message: important (never suggested for tidying, listed as open), keep (never suggested for tidying, no
	// urgency: a person decided it is no mass mail), tidy (a person decided it is: suggested for tidying, nothing open) and
	// done (personal mailboxes; shared ones use their processing state).
	public const MARKS = ['important', 'keep', 'tidy', 'done', 'clear'];
	// Marks for a whole tidy group (keepGroup()): keep, or release the messages of a series not checked yet (business()).
	public const GROUP_MARKS = ['keep', 'release'];
	// Why a message that looks like mass mail is not suggested for tidying (tidyHold()), and the reasons that a tidy mark
	// does not override: what people do with the message.
	// case: a reply in a conversation of which a message is assigned or has a matter (conversation()).
	public const TIDY_HOLDS = ['keep', 'important', 'work', 'link', 'matter', 'case', 'pending', 'business', 'urgent', 'reply', 'deadline', 'unsub'];
	public const TIDY_BOUND = ['work', 'link', 'matter'];
	// The characters of a message's search text in which account() looks for a notice about an account.
	private const ACCOUNT_TEXT = 1500;
	// Why a message to tidy up is to be checked before it is moved (tidyDoubt()): a document or a file of unknown kind
	// attached, a notice about an account or its security (account()), a deadline of advertising (end of an offer?), a
	// deadline left out, an unclear result, and the signs of business (business()): a delivery report of a failure or delay,
	// a reply to an own message, a sender answered before, a known contact or a sender from the company of one
	// (companySender(); both unchecked to users who may not see contacts), a series with an earlier action, an AI result
	// that found no advertising.
	public const TIDY_DOUBTS = ['document', 'filetype', 'account', 'deadline', 'omitted', 'unclear', 'delivery', 'answer', 'correspondence', 'contact', 'company', 'unchecked', 'series', 'notadvert'];
	// Attached images that need no check: these types, with a file name extension of the same type or none.
	private const IMAGE_TYPES = ['image/png' => ['png'], 'image/jpeg' => ['jpg', 'jpeg', 'jpe', 'jfif'], 'image/gif' => ['gif'], 'image/webp' => ['webp']];
	// Attached documents (MAIL_TIDY_DOUBT_DOCUMENT); any other part that is no such image is a file of unknown kind.
	private const DOCUMENT_TYPES = ['application/pdf', 'application/msword', 'application/rtf', 'text/rtf', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint', 'text/plain', 'text/csv', 'text/calendar', 'text/html'];
	private const DOCUMENT_PREFIXES = ['application/vnd.openxmlformats-officedocument.', 'application/vnd.oasis.opendocument.'];
	// AI categories of business (work by themselves only in a result before version 5, rank()), and those that keep a
	// message out of the tidy-up suggestions.
	public const ACTION_CATEGORIES = ['Angebotsanfrage', 'Bestellung', 'Service', 'Reklamation'];
	// Why a message was not sent to the AI (Mail_Service_Ai::input()), named in the list.
	private const MANUAL_REASONS = ['credentials', 'attachment', 'empty', 'unreadable'];
	public const KEEP_CATEGORIES = ['Angebotsanfrage', 'Bestellung', 'Service', 'Reklamation', 'Lieferung', 'Buchhaltung', 'Unklar'];
	// A routine series (representatives()): read messages of the series within these days, none of which led to something.
	private const ROUTINE_SEEN = 3;
	private const ROUTINE_DAYS = 30;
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
	/** @var ?list<int> */
	private ?array $representatives = null;
	/** @var array<int, bool> */
	private array $members = [];
	private ?Mail_Service_Links $links = null;
	private int $pageSize = self::PAGE_SIZE;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$context = DEEC_Mail_Access::context();
		if (!$context) throw new RuntimeException('MAIL_DENIED', 403);
		[$this->clientId, $this->userId] = $context;
		$this->db = $db ?? Mail_Model_Database::adapter();
	}

	// Rows per page of the lists (one of PAGE_SIZES, otherwise PAGE_SIZE), set once per request from the device's choice.
	public function pageSize(?int $size = null): int
	{
		if ($size !== null) $this->pageSize = in_array($size, self::PAGE_SIZES, true) ? $size : self::PAGE_SIZE;
		return $this->pageSize;
	}

	/**
	 * A select whose joins of a message to its AI result and to the decisions on it go by their unique keys. With one large
	 * mailbox next to many small ones the database estimates the messages of each from the average and would otherwise
	 * compare every message with every row of these tables (VM-159). $byId: the messages are read by their IDs, never by
	 * walking a mailbox in the order of the list.
	 */
	private function select(bool $byId = false): Zend_Db_Select
	{
		return new class($this->db, ['mailai' => 'client_message', 'mailfollow' => 'message_user'] + ($byId ? ['mailmessage' => 'PRIMARY'] : [])) extends Zend_Db_Select {
			public function __construct(Zend_Db_Adapter_Abstract $adapter, private array $keys) { parent::__construct($adapter); }

			protected function _getQuotedTable($tableName, $correlationName = null)
			{
				$key = is_string($tableName) ? $this->keys[$tableName] ?? null : null;
				return parent::_getQuotedTable($tableName, $correlationName) . ($key ? " FORCE INDEX ($key)" : '');
			}
		};
	}

	private function mailboxSelect(): Zend_Db_Select
	{
		return $this->db->select()->from(['b' => 'mailbox'], ['id', 'name', 'address'])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = b.clientid AND mu.mailboxid = b.id', [])
			->where('b.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0');
	}

	// AI hints of mailbox b are shown to this user: shared, or this user's own personal mailbox released by its owner. The
	// release depends on the mailbox alone: the tenant's released mailboxes as one subquery, which the database reads once
	// per query instead of checking the release for every message of a list.
	private function aiReleased(): Zend_Db_Expr
	{
		return new Zend_Db_Expr('(b.id IN (SELECT rb.id FROM mailbox rb WHERE rb.clientid = ' . $this->clientId . ' AND ' . Mail_Service_Ai::released('rb')
			. $this->db->quoteInto(" AND (rb.type = 'shared' OR rb.owneruserid = ?)))", $this->userId));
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
	private function visible(string $alias = 'm'): string
	{
		return "(b.type = 'personal' OR $alias.folder IS NULL OR $alias.folder = 'INBOX' OR EXISTS (SELECT 1 FROM mailfolder vf WHERE vf.clientid = $alias.clientid AND vf.mailboxid = $alias.mailboxid"
			. " AND vf.name = $alias.folder AND vf.syncenabled = 1))";
	}

	/** Unread messages of this user per mailbox and folder (null: imported files, shown with the INBOX). @return array<int, array<string, int>> */
	public function unread(): array
	{
		$rows = $this->db->fetchAll($this->db->select()->from(['m' => 'mailmessage'], ['mailboxid', 'folder', 'unread' => new Zend_Db_Expr('COUNT(*)')])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where('m.serverremoved IS NULL AND m.serverdeleted IS NULL')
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
		$rows = $this->db->fetchAll($this->mailboxSelect()->columns(['b.type', 'b.owneruserid', 'b.imaphost', 'b.syncenabled', 'b.syncblocked', 'b.syncstatus', 'b.failures', 'b.lastsuccess', 'b.aimode', 'aireleased' => $this->aiReleased(), 'canwork' => 'mu.canwork'])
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
			. ' f.lastsync, f.deletedsync, f.fullsync, f.servercount, f.pendingcount, f.serverremoved FROM mailfolder f JOIN mailbox b ON b.clientid = f.clientid AND b.id = f.mailboxid'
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
	// Once per mailbox and request: the list context and the list itself check the same membership (scoped()). A second
	// call reads nothing again, so a write path that must check again under a lock reads the rights itself (as the callbacks
	// of moveLocked() do with Mail_Service_Move::allowed()), never through member().
	public function member(int $mailboxId): bool
	{
		return $this->members[$mailboxId] ??= (bool)$this->db->fetchOne($this->mailboxSelect()->where('b.id = ?', $mailboxId));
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
	 * aistate: messages of shared mailboxes with hints shown whose check is in this state (AI_STATES; manual: never sent to
	 * the AI, for example because of credentials or text only in an attachment, and so without a result: to check by a person).
	 * prepared: messages with a reply prepared for this user without a request on the message page (automatically or with
	 * Antworten vorbereiten), written and not yet taken into a draft (Mail_Service_Suggest::prepared(): ready).
	 * sender, recipient: part of a sender's or recipient's name or address; linked: messages assigned to the customers,
	 * contact persons, processes or documents a search for this number, name, title or reference finds (Mail_Service_Links::
	 * search()); object: messages assigned to one of them (type:id, a contact with its contact persons and documents);
	 * followup: with a follow-up day of the team or this user's own reminder; marked: marked as important; worker: requests
	 * of shared mailboxes this user (id) works on or worked on.
	 * view: open, tidy or single (VIEWS, INBOX lists only); since: messages that arrived after this user's last review; group: one
	 * tidy group (mailbox.kind.key, as tidy() names it) of the tidy view.
	 * @return array{q: string, unread: bool, attachments: bool, removed: bool, from: ?string, to: ?string, sender: string, recipient: string, linked: string, object: string, followup: bool, marked: bool, worker: ?int, work: string, aiurgent: bool, aireply: bool, aicategory: string, aistate: string, prepared: bool, view: string, since: bool, group: string}
	 */
	public static function filter(array $input): array
	{
		$date = static function ($value): ?string {
			$date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
			return $date && $date->format('Y-m-d') === $value ? $value : null;
		};
		$query = is_string($input['q'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $input['q']) ?? '') : '';
		$text = static fn($value): string => is_string($value) ? mb_substr(trim(preg_replace('/\s+/u', ' ', $value) ?? ''), 0, self::FIELD_LENGTH, 'UTF-8') : '';
		$object = is_string($input['object'] ?? null) && preg_match('/^([a-z]+):[1-9][0-9]{0,9}$/D', $input['object'], $parts) && isset(Mail_Service_Links::TYPES[$parts[1]]) ? $input['object'] : '';
		return ['q' => mb_substr($query, 0, self::QUERY_LENGTH, 'UTF-8'), 'unread' => ($input['unread'] ?? '') === '1', 'attachments' => ($input['attachments'] ?? '') === '1',
			'unanswered' => ($input['unanswered'] ?? '') === '1', 'unlinked' => ($input['unlinked'] ?? '') === '1',
			'removed' => ($input['removed'] ?? '') === '1', 'from' => $date($input['from'] ?? null), 'to' => $date($input['to'] ?? null),
			'sender' => $text($input['sender'] ?? null), 'recipient' => $text($input['recipient'] ?? null), 'linked' => $text($input['linked'] ?? null), 'object' => $object,
			'followup' => ($input['followup'] ?? '') === '1', 'marked' => ($input['marked'] ?? '') === '1',
			'worker' => filter_var($input['worker'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) ?: null,
			'work' => in_array($input['work'] ?? '', self::WORK_FILTERS, true) ? $input['work'] : '', 'aiurgent' => ($input['aiurgent'] ?? '') === '1', 'aireply' => ($input['aireply'] ?? '') === '1',
			'aicategory' => in_array($input['aicategory'] ?? '', Mail_Service_Ai::CATEGORIES, true) ? $input['aicategory'] : '',
			'aistate' => in_array($input['aistate'] ?? '', self::AI_STATES, true) ? $input['aistate'] : '', 'prepared' => ($input['prepared'] ?? '') === '1', 'view' => $view = in_array($input['view'] ?? '', self::VIEWS, true) ? $input['view'] : '',
			'since' => ($input['since'] ?? '') === '1', 'rank' => $view === 'open' && in_array($input['rank'] ?? '', self::OPEN_RANKS, true) ? $input['rank'] : '',
			'group' => $view === 'tidy' && is_string($input['group'] ?? null) && preg_match('/^[1-9]\d{0,9}\.(?:news|auto|spam)\.[0-9a-f]{64}$/D', $input['group']) ? $input['group'] : '', 'rest' => false];
	}

	/**
	 * The filter of the list of messages below the start view of an INBOX (no view, search or other filter): every message
	 * except those to tidy up, which the start view and the tidy view list (rest). On all of its pages and for moving all of
	 * it, so no message is listed twice; a search or filter finds every message again.
	 */
	public static function rest(array $filter, ?array $folder): array
	{
		$filter += self::filter([]);
		return ['rest' => ($folder === null || $folder['folder'] === Mail_Service_Folders::INBOX) && $filter['view'] === '' && !self::narrowed($filter)] + $filter;
	}

	/** Whether request values name an AI filter that filter() would ignore; such a list must not be marked as read whole. */
	public static function invalidAiFilter(array $input): bool
	{
		$filter = self::filter($input);
		foreach (['aiurgent', 'aireply', 'aicategory', 'aistate'] as $name) if (($input[$name] ?? '') !== '' && in_array($filter[$name], [false, ''], true)) return true;
		return false;
	}

	/**
	 * Whether request values name a filter that filter() would ignore or shorten; an action on the whole list (a check of
	 * existing messages) would cover more than was shown, so it is refused instead.
	 */
	public static function invalidFilter(array $input): bool
	{
		$filter = self::filter($input);
		$query = $input['q'] ?? '';
		if (!is_string($query) || mb_strlen(trim(preg_replace('/\s+/u', ' ', $query) ?? ''), 'UTF-8') > self::QUERY_LENGTH) return true;
		foreach (['sender', 'recipient', 'linked'] as $name) if (!is_string($input[$name] ?? '') || mb_strlen(trim(preg_replace('/\s+/u', ' ', $input[$name] ?? '') ?? ''), 'UTF-8') > self::FIELD_LENGTH) return true;
		foreach (['unread', 'attachments', 'unanswered', 'unlinked', 'removed', 'followup', 'marked', 'aiurgent', 'aireply', 'prepared', 'since'] as $name) if (!in_array($input[$name] ?? '', ['', '1'], true)) return true;
		foreach (['from', 'to', 'object', 'work', 'aicategory', 'aistate', 'view', 'rank', 'group'] as $name) if (($input[$name] ?? '') !== '' && $filter[$name] !== $input[$name]) return true;
		if (($input['worker'] ?? '') !== '' && (string)$filter['worker'] !== $input['worker']) return true;
		return false;
	}

	/**
	 * Whether a filter narrows the list beyond its views (search, read state, attachments, dates, processing state, AI
	 * filters): a review finished on such a list would count messages it never showed as reviewed, so it is refused.
	 */
	public static function narrowed(array $filter): bool
	{
		$filter += self::filter([]);
		return $filter['q'] !== '' || $filter['unread'] || $filter['attachments'] || $filter['unanswered'] || $filter['unlinked'] || $filter['removed'] || $filter['from'] !== null || $filter['to'] !== null || $filter['work'] !== ''
			|| $filter['sender'] !== '' || $filter['recipient'] !== '' || $filter['linked'] !== '' || $filter['object'] !== '' || $filter['followup'] || $filter['marked'] || $filter['worker'] !== null
			|| $filter['aiurgent'] || $filter['aireply'] || $filter['aicategory'] !== '' || $filter['aistate'] !== '' || $filter['prepared'] || $filter['rank'] !== '';
	}

	// Messages of one folder (from folder()), otherwise of the INBOX of the member mailboxes or of one mailbox, narrowed by the
	// filter; tenant, membership and folder visibility come first.
	// $ranked false: a query that computes the rank as its column openrank decides by it itself (first(), ranks()), so the
	// costly rank is not computed a second time for the condition that it is open.
	// $ids: only these messages, read by their IDs (start()).
	private function scoped(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, bool $ranked = true, ?array $ids = null): Zend_Db_Select
	{
		if ($folder !== null) $mailboxId = (int)$folder['id'];
		elseif ($mailboxId !== null && !$this->member($mailboxId)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$filter += self::filter([]);
		$select = $this->select($ids !== null)->from(['m' => 'mailmessage'], [])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where($this->visible());
		if ($mailboxId !== null) $select->where('m.mailboxid = ?', $mailboxId);
		if ($ids !== null) $select->where($ids ? 'm.id IN (' . implode(',', array_map('intval', $ids)) . ')' : '0 = 1');
		$name = $folder['folder'] ?? Mail_Service_Folders::INBOX;
		// Imported files have no folder and belong to the INBOX list.
		$select->where($name === Mail_Service_Folders::INBOX ? '(m.folder = ? OR m.folder IS NULL)' : 'm.folder = ?', $name);
		// A folder no longer on the server only holds messages marked as removed. Messages another program marked for deletion
		// on the server count as removed. Open requests and own ones in progress are listed also when they left the server, so
		// they can still be done.
		$pending = in_array($filter['work'], ['open', 'mine'], true);
		if (!$filter['removed'] && !$pending && ($folder['serverremoved'] ?? null) === null) $select->where('m.serverremoved IS NULL AND m.serverdeleted IS NULL');
		if ($filter['work'] === 'none') $select->where("b.type = 'shared'")->where('m.workstate IS NULL');
		elseif ($filter['work'] !== '') $select->where("b.type = 'shared'")->where('m.workstate = ?', $filter['work'] === 'mine' ? 'progress' : $filter['work']);
		if ($filter['work'] === 'mine') $select->where('m.workuserid = ?', $this->userId);
		if ($filter['unread']) $select->where('COALESCE(r.seen, m.seenatimport) = 0');
		if ($filter['attachments']) $select->where(self::files() . ' > 0');
		if ($filter['unanswered']) $select->where($this->missingReply());
		if ($filter['unlinked']) $select->where('NOT EXISTS (SELECT 1 FROM mailmessagelink ul WHERE ul.clientid = m.clientid AND ul.mailmessageid = m.id)');
		// Dates are days in the tenant time zone; stored times are UTC.
		$utc = static fn(string $day, int $days = 0) => (new DateTimeImmutable($day . ' 00:00:00', $zone))->modify('+' . $days . ' day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		if ($filter['from'] !== null) $select->where('m.receivedutc >= ?', $utc($filter['from']));
		if ($filter['to'] !== null) $select->where('m.receivedutc < ?', $utc($filter['to'], 1));
		if ($filter['q'] !== '') $this->search($select, $filter['q']);
		$like = static fn(string $value): string => '%' . addcslashes($value, '\\%_') . '%';
		if ($filter['sender'] !== '') $select->where('(m.fromname LIKE ? OR m.fromaddress LIKE ?)', $like($filter['sender']));
		if ($filter['recipient'] !== '') $select->where('m.recipients LIKE ?', $like($filter['recipient']));
		// Assignments only to targets the user may see now (one search of at most a few per type); none found: no message.
		if ($filter['object'] !== '' || $filter['linked'] !== '') {
			[$type, $id] = $filter['object'] !== '' ? explode(':', $filter['object']) : [null, 0];
			$select->where((new Mail_Service_Links())->assignedTo($type !== null ? ['type' => $type, 'id' => (int)$id] : null, $filter['linked']));
		}
		if ($filter['followup']) $select->where($this->db->quoteInto('EXISTS (SELECT 1 FROM mailfollow wf WHERE wf.clientid = m.clientid AND wf.mailmessageid = m.id AND wf.userid IN (0, ?) AND wf.followup IS NOT NULL)', $this->userId));
		if ($filter['marked']) $select->where("m.mark = 'important'");
		if ($filter['worker'] !== null) $select->where("b.type = 'shared'")->where('m.workuserid = ?', $filter['worker']);
		// AI filters only narrow: results of mailboxes whose hints are shown to this user; none when the tenant is not enabled.
		if ($filter['aiurgent'] || $filter['aireply'] || $filter['aicategory'] !== '') {
			if (!Mail_Service_Ai::enabled($this->clientId)) $select->where('0 = 1');
			$select->join(['ai' => 'mailai'], "ai.clientid = m.clientid AND ai.mailboxid = m.mailboxid AND ai.mailmessageid = m.id AND ai.checked IS NOT NULL", [])
				->where($this->aiReleased())->where("b.aimode <> 'off'");
			if ($filter['aiurgent']) $select->where("ai.priority = 'dringend'");
			if ($filter['aireply']) $select->where("ai.reply = 'ja'");
			if ($filter['aicategory'] !== '') $select->where('ai.category = ?', $filter['aicategory']);
		}
		// State of the check: never checked or dropped without a result (no work item to show), pending (also queued, also
		// a repeated check of a result), failed, not sent to the AI and without a result (manual), or a result not being
		// checked again.
		if ($filter['aistate'] !== '') {
			if (!Mail_Service_Ai::enabled($this->clientId)) $select->where('0 = 1');
			$select->where($this->aiReleased())->where("b.aimode <> 'off'");
			$join = 'ais.clientid = m.clientid AND ais.mailmessageid = m.id';
			if ($filter['aistate'] === 'unchecked') $select->joinLeft(['ais' => 'mailai'], $join, [])->where("ais.id IS NULL OR ais.state = 'discarded' AND ais.checked IS NULL");
			elseif ($filter['aistate'] === 'checked') $select->join(['ais' => 'mailai'], $join, [])->where('ais.checked IS NOT NULL')->where("ais.state NOT IN ('queued', 'waiting', 'running')");
			elseif ($filter['aistate'] === 'manual') $select->join(['ais' => 'mailai'], $join, [])->where("ais.state = 'manual' AND ais.checked IS NULL");
			else $select->join(['ais' => 'mailai'], $join, [])->where('ais.state IN (?)', $filter['aistate'] === 'pending' ? ['queued', 'waiting', 'running'] : ['failed']);
		}
		// A reply prepared for this user and ready, as the list marks it (Mail_Service_Suggest::prepared()): only where the
		// mailbox's AI hints are shown, as for the other AI filters.
		if ($filter['prepared']) $select->where($this->aiExpected())->where('EXISTS (SELECT 1 FROM mailsuggest ps WHERE ps.clientid = m.clientid AND ps.mailmessageid = m.id AND ps.userid = ' . $this->userId
			. " AND ps.origin IS NOT NULL AND ps.state = 'done' AND ps.draftid IS NULL)");
		// Since the last review this user finished: opening, retrieving and colleagues' work do not move it.
		if ($filter['since']) $select->joinLeft(['rv' => 'mailreview'], $this->db->quoteInto('rv.clientid = m.clientid AND rv.mailboxid = m.mailboxid AND rv.userid = ?', $this->userId), [])
			->where('m.id > COALESCE(rv.lastid, 0)');
		$rest = $filter['rest'] && $filter['view'] === '';
		if ($filter['view'] !== '' || $rest) {
			// The views and the rest of the start view belong to the INBOX.
			if ($name !== Mail_Service_Folders::INBOX) $select->where('0 = 1');
			$this->viewJoins($select);
		}
		// Exactly the messages the tidy view leaves out.
		if ($rest) $select->where('m.fromaddress <=> b.address OR ' . $this->tidyKind() . ' IS NULL OR ' . $this->open($zone));
		if ($filter['view'] !== '') {
			// Own messages (copies sent from the mailbox's address) are neither open nor mass mail.
			$select->where('NOT (m.fromaddress <=> b.address)');
			// Done matters rank 0 (rank()); excluding them first keeps a large mailbox's done messages out of the ranking.
			if ($filter['view'] === 'open') {
				// Only a decision, a reminder, a check, an unread message, a mark, a team request or a response to check can be
				// open (rank()): other read mail of a large mailbox never reaches the costly ranking. Of a response to check only
				// the sender is looked up here; whether it was answered the rank decides. A message leaves the open view only
				// when it is done, answered or moved, never because of its age.
				$select->where($this->openable($zone));
				if ($ranked) $select->where($this->rank($zone) . ' > 0');
				// One rank of the overview. Its number is appended, not bound: binding would replace every ? of the patterns in rank().
				if ($filter['rank'] !== '') $select->where($this->rank($zone) . ' = ' . (int)array_search($filter['rank'], self::OPEN_RANKS, true));
			} else {
				// What is open is listed there only, so no message is in both views: an unread one to check moves here once read.
				// Values are appended quoted, not bound: binding would replace every ? of the composed expressions (as for the rank above).
				$select->where($this->tidyKind() . ' IN (' . $this->db->quote(self::TIDY_KINDS) . ')')->where('NOT ' . $this->open($zone));
				// The candidates to check (tidyDoubt()).
				if ($filter['view'] === 'single') $select->where($this->tidyDoubt() . ' IS NOT NULL');
			}
			if ($filter['group'] !== '') {
				[$group, $kind, $key] = explode('.', $filter['group']);
				$select->where('m.mailboxid = ?', (int)$group)->where($this->tidyKind() . ' = ' . $this->db->quote($kind))->where($this->tidyKey() . ' = ' . $this->db->quote($key));
			}
		}
		return $select;
	}

	// The AI result of message m, the matter as people decided it and this user's private reminder (Mail_Service_Follow),
	// by which the views rank and group.
	private function viewJoins(Zend_Db_Select $select): Zend_Db_Select
	{
		return $select->joinLeft(['ait' => 'mailai'], 'ait.clientid = m.clientid AND ait.mailmessageid = m.id', [])
			->joinLeft(['mf' => 'mailfollow'], 'mf.clientid = m.clientid AND mf.mailmessageid = m.id AND mf.userid = 0', [])
			->joinLeft(['mp' => 'mailfollow'], $this->db->quoteInto('mp.clientid = m.clientid AND mp.mailmessageid = m.id AND mp.userid = ?', $this->userId), []);
	}

	// Files attached to message m: its parts without the images its text embeds (Mail_Service_Import::fileCount()); all
	// stored parts until the mail worker counted a message stored before (Mail_Service_Sync::fileBackfill()).
	public static function files(string $alias = 'm'): string
	{
		return "COALESCE($alias.filecount, $alias.attachmentcount)";
	}

	// Contacts of the tenant that owns the contact data (Mail_Service_Links::owner()), for the rules on known senders.
	private function links(): Mail_Service_Links
	{
		return $this->links ??= new Mail_Service_Links($this->db);
	}

	/**
	 * An automatic notification or list message of m from the address of a contact or contact person (active entries of
	 * the contact tenant, exact address) without a shown AI result: never tidied or left out of "to check" before a check
	 * or a person decided, since headers alone do not prove that a known business partner wants nothing. Suspected spam
	 * stays spam: sender addresses of spam are forged as a rule.
	 */
	private function known(): string
	{
		return "(COALESCE(m.bulkkind, '') IN ('auto', 'list') AND NOT " . $this->aiResult() . ' AND ' . $this->knownSender() . ')';
	}

	// The sender of m is a contact or contact person (active entries of the contact tenant, exact address).
	private function knownSender(): string
	{
		$owner = $this->links()->owner('contact');
		if ($owner <= 0) return '0';
		return '(EXISTS (SELECT 1 FROM email ke'
			. " LEFT JOIN contactperson kp ON ke.controller = 'contactperson' AND kp.clientid = ke.clientid AND kp.id = ke.parentid AND kp.deleted = 0 AND kp.module = 'contacts' AND kp.controller = 'contact'"
			. " JOIN contact kc ON kc.clientid = ke.clientid AND kc.id = IF(ke.controller = 'contact', ke.parentid, kp.parentid) AND kc.deleted = 0"
			. $this->db->quoteInto(" WHERE ke.clientid = ? AND ke.deleted = 0 AND ke.module = 'contacts' AND ke.controller IN ('contact', 'contactperson')", $owner)
			. ' AND ke.email = CONVERT(m.fromaddress USING utf8)))';
	}

	/**
	 * The sender of m writes from the company of a contact: the domain of its address is that of a stored address of an
	 * active contact of the contact tenant (or of one of its contact persons) and the host of the contact's stored website
	 * (without www.), and neither that of the tenant itself (its address and website) nor that of the mailbox. A domain of
	 * free mail is no contact's website, so it counts for no one; a subdomain is another domain. One subquery for the
	 * query, independent of m.
	 */
	private function companySender(): string
	{
		$owner = $this->links()->owner('contact');
		if ($owner <= 0) return '0';
		$domain = "LOWER(SUBSTRING_INDEX(m.fromaddress, '@', -1))";
		$at = static fn(string $alias) => "LOWER(SUBSTRING_INDEX($alias.email, '@', -1)) = kh.host";
		return "($domain <> LOWER(SUBSTRING_INDEX(b.address, '@', -1)) AND $domain IN (SELECT kh.host FROM (SELECT " . self::host('ki.internet') . ' AS host, ki.parentid FROM internet ki'
			. $this->db->quoteInto(" WHERE ki.clientid = ? AND ki.deleted = 0 AND ki.module = 'contacts' AND ki.controller = 'contact') kh", $owner)
			. $this->db->quoteInto(' JOIN contact kc ON kc.clientid = ? AND kc.id = kh.parentid AND kc.deleted = 0', $owner)
			. " WHERE kh.host LIKE '%_._%' AND (EXISTS (SELECT 1 FROM email ke WHERE ke.parentid = kc.id AND ke.clientid = kc.clientid AND ke.deleted = 0 AND ke.module = 'contacts' AND ke.controller = 'contact' AND " . $at('ke') . ')'
			. " OR EXISTS (SELECT 1 FROM contactperson kp JOIN email pe ON pe.parentid = kp.id AND pe.clientid = kp.clientid AND pe.deleted = 0 AND pe.module = 'contacts' AND pe.controller = 'contactperson'"
			. " WHERE kp.parentid = kc.id AND kp.clientid = kc.clientid AND kp.deleted = 0 AND kp.module = 'contacts' AND kp.controller = 'contact' AND " . $at('pe') . '))'
			. ' AND NOT EXISTS (SELECT 1 FROM client oc WHERE ' . $this->db->quoteInto('oc.id IN (?)', array_values(array_unique([$this->clientId, $owner])))
			. " AND (LOWER(SUBSTRING_INDEX(oc.email, '@', -1)) = kh.host OR " . self::host('oc.website') . ' = kh.host))))';
	}

	// The host of a stored website (with or without scheme, user, www., port, path), lower case.
	private static function host(string $column): string
	{
		return "REGEXP_REPLACE(LOWER(TRIM($column)), '^(?:[a-z][a-z0-9+.-]*://|//)?(?:[^@/?#]*@)?(?:www[.])?([^/?#:]*?)[.]?(?:[/?#:].*)?$', '\\\\1')";
	}

	/**
	 * A message of the other side that may want an answer and has none (replied()): not from the mailbox's own address, no
	 * automatic notification, mailing list or suspected spam (information, not a request), and not done. The filter
	 * "unanswered" and the rank "response" share it.
	 */
	private function missingReply(): string
	{
		return '(' . $this->answerable() . ' AND ' . $this->replied() . " = '')";
	}

	// The conditions of missingReply() on m's own columns, checked before the lookups of an answer (also of a reply prepared
	// without a request, Mail_Service_Suggest::run() with $prepare).
	public static function answerable(): string
	{
		return "NOT (m.fromaddress <=> b.address) AND COALESCE(m.bulkkind, '') NOT IN ('auto', 'list', 'spam')"
			. " AND NOT (m.workstate <=> 'done' AND b.type = 'shared' OR m.mark <=> 'done' AND b.type = 'personal')";
	}

	// A response to check (rank 6): a message of a known contact or of the company of one (companySender()) without a shown AI result and without an answer
	// (missingReply()) that waited one working day (responseSince()), however old. Its own columns first, then one index
	// lookup of the sender, then those of an answer. Only for users who may see contacts: the rank would name the sender
	// a contact, which the list tells no one else.
	// $answered false: without the lookups of an answer, for the open view's first selection (scoped()).
	private function response(DateTimeZone $zone, bool $answered = true): string
	{
		if (!$this->links()->allowed('contact')) return '0';
		return '(NOT ' . $this->aiResult() . ' AND m.receivedutc <= ' . $this->db->quote(self::responseSince(Mail_Service_Deadline::now(), $zone))
			. ' AND ' . $this->answerable() . ' AND (' . $this->knownSender() . ' OR ' . $this->companySender() . ')' . ($answered ? ' AND ' . $this->replied() . " = ''" : '') . ')';
	}

	/**
	 * The latest receipt (UTC) of a message that has waited RESPONSE_HOURS of working time by $now: Monday to Friday between
	 * the hours of WORKDAY in $zone; evenings, nights and weekends do not count. A message of Friday 15:00 has waited one hour
	 * by 16:00 and seven more by Monday 15:00.
	 */
	public static function responseSince(DateTimeImmutable $now, DateTimeZone $zone): string
	{
		[$start, $end] = self::WORKDAY;
		$time = $now->setTimezone($zone);
		$left = self::RESPONSE_HOURS * 3600;
		for ($day = 0; $day < 14; $day++) {
			$open = $time->setTime($start, 0);
			$close = $time->setTime($end, 0);
			if ((int)$time->format('N') <= 5 && $time > $open) {
				$until = min($time, $close);
				$worked = $until->getTimestamp() - $open->getTimestamp();
				if ($worked >= $left) { $time = $until->setTimestamp($until->getTimestamp() - $left); break; }
				$left -= $worked;
			}
			$time = $time->modify('-1 day')->setTime($end, 0);
		}
		return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
	}

	// What people do with message m, which neither a mark nor its features override: a request a person took or reopened
	// in a shared mailbox, an ERP assignment, a matter people decided or a follow-up.
	private function bound(): array
	{
		return ['work' => "b.type = 'shared' AND (m.workstate = 'progress' OR m.workstate = 'open' AND m.workby IS NOT NULL)",
			'link' => 'EXISTS (SELECT 1 FROM mailmessagelink tl WHERE tl.clientid = m.clientid AND tl.mailmessageid = m.id)',
			// An active matter only: a need, a day a person confirmed, a follow-up; a matter emptied again (its row stays) binds nothing.
			'matter' => 'mf.need IS NOT NULL OR mf.deadlineset <=> 1 AND mf.deadline IS NOT NULL OR ' . self::followup() . ' IS NOT NULL'];
	}

	// What a person decided about the next step of message m (the open view's way on without a decision, block 7): a request
	// taken or reopened by a person in a shared mailbox, also by a colleague (bound()); a day of the matter confirmed or no
	// deadline chosen; a follow-up of the matter or this user's own; a need a person set. A matter emptied again, an AI day
	// alone, a mark, an assignment or reading decides nothing; other users' private reminders are never joined (viewJoins()).
	private function decided(): string
	{
		return '(' . $this->bound()['work'] . ' OR mf.deadlineset <=> 1 OR mf.followup IS NOT NULL OR mp.followup IS NOT NULL OR mf.need IS NOT NULL)';
	}

	// Done: the shared processing state, the owner's mark in a personal mailbox (rank() 0).
	private function done(): string
	{
		return "(m.workstate <=> 'done' AND b.type = 'shared' OR m.mark <=> 'done' AND b.type = 'personal')";
	}

	// A person marked m to tidy up (MARKS) and nothing bound() keeps it.
	private function tidied(): string
	{
		return "(m.mark <=> 'tidy' AND NOT (" . implode(' OR ', $this->bound()) . '))';
	}

	/**
	 * The AI read that nothing is to be done about message m, which starts no conversation: a result that asks no reply, names
	 * no kind of response, is of normal priority and not unclear, of a message without In-Reply-To or References (a reply, as
	 * an answer to a matter we wait on, stays what it was). Open on its arrival in a shared mailbox it is then no work
	 * (rank()); the INBOX list names the reason (stated(), MAIL_OPEN_AI_IDLE).
	 */
	private function idle(): string
	{
		return '(' . $this->aiResult() . " AND ait.reply = 'nein' AND COALESCE(ait.replykind, '') = '' AND ait.priority = 'normal' AND ait.category <> 'Unklar'"
			. " AND COALESCE(m.inreplyto, '') = '' AND COALESCE(m.threadreferences, '') = '')";
	}

	// The stored AI result of message m (alias ait) is shown to this user: tenant enabled, hints of the mailbox shown and
	// released; also while a repeated check of it waits, runs or failed.
	private function aiResult(): string
	{
		if (!Mail_Service_Ai::enabled($this->clientId)) return '0';
		return "(ait.checked IS NOT NULL AND b.aimode <> 'off' AND " . $this->aiReleased() . ')';
	}

	// Hints are shown for the mailbox of m, so a missing or failed check is something to do.
	private function aiExpected(): string
	{
		if (!Mail_Service_Ai::enabled($this->clientId)) return '0';
		return "(b.aimode <> 'off' AND " . $this->aiReleased() . ')';
	}

	// A later message n of the other side in the mailbox of m that replies to m (In-Reply-To), received after it, open in the
	// same folder and asking a reply by its AI result (not advertising): m's own need of a reply is listed with n, one row per
	// conversation (rank(); one step, as replied()); n names m (rows(), earlier). Whatever else m has keeps it listed, and once
	// n is done m is listed again. Only where hints of the mailbox are shown to this user (aiExpected(), as aiResult()):
	// elsewhere a stored result folds and names nothing. n's index first, then its result by key.
	private function followed(): string
	{
		if (!Mail_Service_Ai::enabled($this->clientId)) return '0 = 1';
		return '(' . $this->aiExpected() . " AND m.messageid <> '' AND EXISTS (SELECT 1 FROM mailmessage n FORCE INDEX (mailbox_inreplyto) STRAIGHT_JOIN mailai an ON an.clientid = n.clientid AND an.mailmessageid = n.id"
			. " WHERE n.clientid = m.clientid AND n.mailboxid = m.mailboxid AND n.inreplyto = m.messageid AND n.id <> m.id AND n.receivedutc >= m.receivedutc AND NOT (n.fromaddress <=> b.address)"
			. " AND n.folder <=> m.folder AND n.serverremoved IS NULL AND n.serverdeleted IS NULL AND NOT (n.workstate <=> 'done' AND b.type = 'shared' OR n.mark <=> 'done' AND b.type = 'personal' OR n.mark <=> 'tidy')"
			. " AND an.checked IS NOT NULL AND an.reply = 'ja' AND an.category <> 'Werbung'))";
	}

	// A sent answer to m: one sent through DEWAWI, or a message of the mailbox from its own address that refers to m (sent
	// with another mail program and retrieved); also one to a later message n of the mailbox that replies to m (In-Reply-To),
	// sent after m, as the conversation overview counts it (one step; longer chains only there). Its time, '' when none is
	// known; an answer elsewhere stays unknown. Only the reply state: m's own matter, deadline and hints stay.
	public static function replied(): string
	{
		$send = "s.clientid = m.clientid AND s.kind IN ('reply', 'replyall') AND s.state IN ('accepted', 'partial')";
		// The follow-ups n first, by their In-Reply-To, then their answers by index: read by its receipt time instead, each
		// message would scan the newer ones of its mailbox.
		$later = 'FROM mailmessage n FORCE INDEX (mailbox_inreplyto) STRAIGHT_JOIN %s WHERE n.clientid = m.clientid AND n.mailboxid = m.mailboxid AND n.inreplyto = m.messageid AND n.id <> m.id';
		return "GREATEST(COALESCE((SELECT MAX(s.finished) FROM mailsend s WHERE $send AND s.sourceid = m.id), ''),"
			. ' COALESCE((SELECT MAX(o.receivedutc) FROM mailmessage o WHERE o.clientid = m.clientid AND o.mailboxid = m.mailboxid AND o.inreplyto = m.messageid AND o.fromaddress = b.address), \'\'),'
			. ' COALESCE((SELECT MAX(s.finished) ' . sprintf($later, "mailsend s FORCE INDEX (source_send) ON $send AND s.sourceid = n.id") . ' AND s.finished >= m.receivedutc), \'\'),'
			. ' COALESCE((SELECT MAX(o.receivedutc) ' . sprintf($later, 'mailmessage o FORCE INDEX (mailbox_inreplyto) ON o.clientid = n.clientid AND o.mailboxid = n.mailboxid AND o.inreplyto = n.messageid AND o.fromaddress = b.address')
			. " AND n.messageid <> '' AND o.receivedutc >= m.receivedutc), ''))";
	}

	// The day of message m's deadline: the one people confirmed (or none when they removed it), else the day its AI deadline
	// names, unless it ended and asks for nothing (expired()); a period of minutes or hours that ended on a result that asks
	// for something (asks()) names the day it ended, in the time zone of the list at that time (day()).
	private function deadline(DateTimeZone $zone): string
	{
		[, $minutes] = $this->period();
		return $this->window($zone, 'NULL', self::day($zone, "m.receivedutc + INTERVAL $minutes MINUTE"), 'ait.duedate', 'IF(mf.deadlineset <=> 1, mf.deadline, NULL)');
	}

	// The earlier of message m's deadline (deadline()) and follow-up (followup()), the deadline evaluated once.
	private function due(DateTimeZone $zone): string
	{
		$followup = self::followup();
		return "IF($followup IS NULL, " . $this->deadline($zone) . ", LEAST($followup, COALESCE(" . $this->deadline($zone) . ", $followup)))";
	}

	/**
	 * The fields of message m's stored AI result ask something of us: a reply, by the kinds of the response (since
	 * instruction version 5) a written reply, a call back, another action or internal work, and before version 5, without
	 * kinds, any category but Sonstiges, Werbung and Unklar. The one rule by which an AI deadline that ended keeps a message
	 * due or only leaves it to check (window()), which also makes sure the result is shown.
	 */
	private function asks(): string
	{
		return "(ait.reply = 'ja' OR COALESCE(ait.replykind, '') <> '' OR ait.replykind IS NULL AND ait.category NOT IN ('Sonstiges', 'Werbung', 'Unklar'))";
	}

	/**
	 * Whether the AI's deadline of message m names only a period of minutes or hours after its number and no other day or
	 * number ("innerhalb von 10 Minuten", "24h"; Mail_Service_Language::MINUTES, HOURS) that ended since the message arrived,
	 * never null, and the length of that period in minutes. @return array{string, string}
	 */
	private function period(): array
	{
		$language = Mail_Service_Language::class;
		$text = 'LOWER(ait.deadline)';
		$units = $language::any($language::MINUTES) . '|' . $language::any($language::HOURS);
		$period = $this->db->quote('(*UCP)^[^0-9]*(?<!\p{L})(?:[0-9]{1,4}\s*|(?:' . $language::any($language::ONE) . ')\s+)(?:' . $units . ')\.?(?!\p{L})[^0-9]*$');
		$days = $this->db->quote('(*UCP)(?<!\p{L})(?:' . implode('|', array_map([$language, 'any'], [$language::TOMORROW, $language::AFTER_TOMORROW, $language::WEEKDAYS, $language::MONTHS])) . ')(?!\p{L})');
		$hours = $this->db->quote('(*UCP)(?<!\p{L})(?:' . $language::any($language::HOURS) . ')\.?(?!\p{L})');
		$minutes = "CAST(COALESCE(NULLIF(REGEXP_SUBSTR($text, '[0-9]+'), ''), '1') AS UNSIGNED) * IF($text REGEXP $hours, 60, 1)";
		return ["COALESCE(ait.deadline <> '' AND $text REGEXP $period AND NOT $text REGEXP $days AND m.receivedutc + INTERVAL $minutes MINUTE < " . $this->db->quote(Mail_Service_Deadline::now()->format('Y-m-d H:i:s')) . ', 0)', $minutes];
	}

	/**
	 * The AI deadline of message m as the SQL of the case that applies, its rule evaluated once (VM-209). $none: people
	 * confirmed or removed a deadline, or no AI result is shown. $period: a period that ended (period()) on a result
	 * that asks something (asks()), due on the day it ended. $expired (expired()): it ended and is no obligation of ours, a
	 * period that ended on a result that asks nothing, on automatic or mass mail by its headers or on a notice about an
	 * account or its security (account()), as a rule the validity of a code, link or session; or a day it named that has
	 * passed on a result that asks nothing, such as the end of an offer or of a link's validity, or that is today or passed
	 * on a notice about an account or its security, also with a time ("gültig bis 30.12. 10:15"): a login link is never a
	 * task, its notice stays to check. $day: otherwise, the day the AI named (ait.duedate, NULL when none); a real deadline
	 * of a result that asks something stays due. A later message of the conversation with a day of its own (superseded())
	 * takes the place of m's AI deadline ($none).
	 */
	private function window(DateTimeZone $zone, string $expired, string $period, string $day, string $none): string
	{
		[$ended] = $this->period();
		$today = $this->db->quote(Mail_Service_Deadline::now()->setTimezone($zone)->format('Y-m-d'));
		$asks = $this->asks();
		return 'IF(NOT (mf.deadlineset <=> 1) AND ' . $this->aiResult() . ' AND NOT ' . $this->superseded() . ", CASE $ended WHEN 1 THEN IF(COALESCE(NOT ($asks AND NOT COALESCE(m.bulkkind, '') IN ('auto', 'list', 'spam') AND NOT "
			. $this->account() . "), 0), $expired, $period) ELSE IF(COALESCE(ait.duedate < $today AND NOT $asks OR ait.duedate <= $today AND " . $this->account() . ", 0), $expired, $day) END, $none)";
	}

	/**
	 * A later message of the other side in the mailbox of m that replies to m or to our answer to it (In-Reply-To: sent
	 * through DEWAWI, or from the mailbox's own address) and whose checked AI result names a day of its own: the day of the
	 * conversation moved on (a new appointment, a rescheduled pickup), so m's AI deadline names none (window()); the later
	 * message is listed with its own day. Only a link by the headers counts, never the subject; m's other needs stay. A later
	 * message deleted or removed on the server, or one in a folder of a shared mailbox not released to its members
	 * (visible()), takes nothing away.
	 */
	private function superseded(): string
	{
		// Each way of linking reads the replies by their In-Reply-To key (mailbox_inreplyto) instead of the whole mailbox
		// per message (VM-227): one lookup finds a reply to the message and our own answer to it, a second our answer sent
		// through DEWAWI; a message without a Message-ID has none.
		$later = fn(string $n): string => "$n.clientid = m.clientid AND $n.mailboxid = m.mailboxid AND $n.id <> m.id AND NOT ($n.fromaddress <=> b.address)"
			. " AND $n.receivedutc > m.receivedutc AND $n.serverremoved IS NULL AND $n.serverdeleted IS NULL AND " . $this->visible($n)
			. " AND EXISTS (SELECT 1 FROM mailai na WHERE na.clientid = $n.clientid AND na.mailmessageid = $n.id AND na.checked IS NOT NULL AND na.duedate IS NOT NULL)";
		return "IF(COALESCE(m.messageid, '') = '', 0, EXISTS (SELECT 1 FROM mailmessage x WHERE x.clientid = m.clientid AND x.mailboxid = m.mailboxid AND x.inreplyto = m.messageid"
			. ' AND (' . $later('x') . " OR x.fromaddress <=> b.address AND x.messageid <> '' AND EXISTS (SELECT 1 FROM mailmessage n WHERE n.inreplyto = x.messageid AND " . $later('n') . ')))'
			. " OR EXISTS (SELECT 1 FROM mailsend s JOIN mailmessage n ON n.inreplyto = s.messageid WHERE s.clientid = m.clientid AND s.sourceid = m.id AND s.state IN ('accepted', 'partial') AND s.messageid <> '' AND " . $later('n') . '))';
	}

	/**
	 * The AI's deadline of message m ended and is no obligation of ours (window()): 1, 2 for a notice about an account or its
	 * security (account()), else 0. It raises neither urgency nor rank and names no day (deadline()); the message is to be
	 * checked (rank()), as another person may have asked for the link or code.
	 */
	private function expired(DateTimeZone $zone): string
	{
		return $this->window($zone, 'IF(' . $this->account() . ', 2, 1)', '0', '0', '0');
	}

	/**
	 * The day (DATE) of the UTC time $utc (SQL) in $zone by the offset the zone has at that time, not today's (VM-209): one
	 * lookup of $utc among the changes of the zone from 1970 to a year from now (INTERVAL()); before 1970 the offset of then.
	 */
	private static function day(DateTimeZone $zone, string $utc): string
	{
		$changes = $zone->getTransitions(0, time() + 366 * 86400) ?: [['offset' => $zone->getOffset(new DateTimeImmutable())]];
		if (count($changes) === 1) return "DATE($utc + INTERVAL {$changes[0]['offset']} SECOND)";
		// TO_SECONDS() counts from the year 0, without a session time zone: 62167219200 seconds before 1970.
		$at = implode(', ', array_map(static fn(array $change) => $change['ts'] + 62167219200, array_slice($changes, 1)));
		return "DATE($utc + INTERVAL ELT(INTERVAL(TO_SECONDS($utc), $at) + 1, " . implode(', ', array_column($changes, 'offset')) . ') SECOND)';
	}

	// Message m is due by what people set: a deadline they confirmed or a follow-up today (tenant time zone) or past.
	private function peopleDue(DateTimeZone $zone): string
	{
		$today = $this->db->quote(Mail_Service_Deadline::now()->setTimezone($zone)->format('Y-m-d'));
		return "COALESCE(mf.deadlineset <=> 1 AND mf.deadline <= $today OR " . self::followup() . " <= $today, 0)";
	}

	// The earliest follow-up day of message m: the one of its matter or this user's private reminder.
	private static function followup(): string
	{
		return 'LEAST(COALESCE(mf.followup, mp.followup), COALESCE(mp.followup, mf.followup))';
	}

	// While we wait: a message of the other side arrived in the mailbox that refers to m by its full Message-ID (In-Reply-To
	// or one of its References), or to one of our answers to m (sent through DEWAWI, or from the mailbox's own address),
	// at or after the time the matter was set to waiting, never before: an older answer does not close a newer decision,
	// and the order of import does not count. Other branches of the conversation, which refer to neither, stay apart.
	private function answered(): string
	{
		return '(m.messageid IS NOT NULL AND m.messageid <> \'\' AND EXISTS (SELECT 1 FROM mailmessage n WHERE ' . $this->answer() . '))';
	}

	// The newest such answer (answered()), which the open view offers to reply to; NULL without one.
	private function answer(bool $newest = false): string
	{
		$refers = static fn(string $id) => "(n.inreplyto = $id OR LOCATE(CONCAT(' ', $id, ' '), CONCAT(' ', COALESCE(n.threadreferences, ''), ' ')) > 0)";
		$decision = "(SELECT MAX(l.created) FROM mailfollowlog l WHERE l.clientid = m.clientid AND l.mailmessageid = m.id AND l.userid = 0 AND l.action = 'need' AND l.value LIKE 'waiting%')";
		$condition = "n.clientid = m.clientid AND n.mailboxid = m.mailboxid AND n.id <> m.id AND NOT (n.fromaddress <=> b.address)"
			// After the decision to wait: received then or later, or stored then or later (an answer fetched late is new to us;
			// stored in the same second as the decision, whichever came first, the answer stays visible); without a decision
			// after m.
			. " AND COALESCE(n.receivedutc >= $decision OR n.created >= $decision, n.receivedutc >= m.receivedutc) AND (" . $refers('m.messageid')
			. " OR EXISTS (SELECT 1 FROM mailsend s WHERE s.clientid = m.clientid AND s.sourceid = m.id AND s.state IN ('accepted', 'partial') AND " . $refers('s.messageid') . ')'
			. " OR EXISTS (SELECT 1 FROM mailmessage o WHERE o.clientid = m.clientid AND o.mailboxid = m.mailboxid AND o.fromaddress <=> b.address AND o.inreplyto = m.messageid"
			. " AND o.messageid IS NOT NULL AND o.messageid <> '' AND " . $refers('o.messageid') . '))';
		return $newest ? "(SELECT n.id FROM mailmessage n WHERE $condition ORDER BY n.receivedutc DESC, n.id DESC LIMIT 1)" : $condition;
	}

	/**
	 * What may be open at all (scoped(), open()): not done, and a decision, a reminder, a check that asks for something
	 * (aiAsks()), an unread message, a mark, a team request or a response to check; read mail without any of these never
	 * reaches the costly ranking, also when every message of a large mailbox was checked.
	 */
	private function openable(DateTimeZone $zone): string
	{
		return "(m.workstate IS NULL OR m.workstate <> 'done' OR b.type <> 'shared') AND (m.mark IS NULL OR m.mark <> 'done' OR b.type <> 'personal')"
			. " AND (mf.id IS NOT NULL OR mp.id IS NOT NULL OR " . $this->aiAsks() . " OR COALESCE(r.seen, m.seenatimport) = 0 OR m.mark = 'important' OR b.type = 'shared' AND m.workstate IN ('open', 'progress')"
			. ' OR ' . $this->response($zone, false) . ')';
	}

	/**
	 * The fields of message m's stored check (alias ait) by which rank() can open it: urgent, a reply asked for, work by
	 * its category or the kinds of the response, a deadline with or without a certain day, an unclear field, or a check
	 * that failed or needs a person. Wider than rank(), which also asks whether the result is shown; a check that asks
	 * nothing leaves a read message to the other conditions of openable().
	 */
	private function aiAsks(): string
	{
		return $this->db->quoteInto("(ait.priority IN ('dringend', 'unklar') OR ait.reply IN ('ja', 'unklar') OR ait.category IN (?)", array_merge(self::ACTION_CATEGORIES, ['Unklar']))
			. " OR FIND_IN_SET('handlung', ait.replykind) > 0 OR FIND_IN_SET('intern', ait.replykind) > 0 OR ait.duedate IS NOT NULL OR ait.deadline <> ''"
			. " OR FIND_IN_SET('deadline', ait.omitted) > 0 OR ait.state IN ('failed', 'manual'))";
	}

	/** Whether the message is listed in the open view (openable() and a rank); never null, so its negation is exact. */
	private function open(DateTimeZone $zone): string
	{
		return 'COALESCE(' . $this->openable($zone) . ' AND ' . $this->rank($zone) . ' > 0, 0)';
	}

	/**
	 * Open rank of message m (OPEN_RANKS), 0 when nothing is open: done ones (the shared processing state, the owner's mark
	 * in a personal mailbox) never are, nor advertising the AI asks nothing for (advert()) that no person kept, marked as
	 * important, took up, assigned or gave a matter (bound()) and that answers no own message (answers(): the AI's reading
	 * alone never makes a reply in a conversation mere advertising): its deadline or unclear field is a doubt under
	 * "Aufräumen" only, never a second item here. 1 due: a deadline people confirmed or a follow-up is today (tenant time
	 * zone) or past, or the deadline only the AI named while people decided nothing about the matter (a decision such as
	 * "Wir warten" or a follow-up after today comes before an unconfirmed AI deadline, which stays a hint; peopleDue()). What people decided comes next and is never replaced by an AI result: waiting (3 once an answer arrived, else 5), a reply (3) or
	 * internal work (4). An AI deadline that ended on a result that asks nothing, or a period of a code, link or session
	 * (expired()), is to check (7), never urgent, unless a person marked the message as important, took it up or follows it
	 * up; one of a result that asks something (asks()) is due (1), a period by the day it ended. Otherwise 2 urgent, 7 to check: a deadline the AI named without a certain day (vague, two days,
	 * impossible) or had to leave out (unclarified(): until a person confirms or removes it), 3 a reply asked for and not
	 * known to be sent (a written one or a call back by its kinds), 4 work by the kinds of the response (another
	 * action, also after a reply was sent, or internal work without a written reply), by the AI category alone only for a
	 * result before version 5, a request of a shared mailbox open or in progress, marked as important,
	 * or a deadline whose day is certain and later (no reason to hurry before its day; the list sorts it by that day within
	 * its rank), 5 waiting: answered (a sent reply alone closes nothing) or a follow-up later, also one people set on a
	 * deadline only the AI named that is due, until its day, 7 to check: a business category
	 * alone of a result since version 5 that names neither a reply nor an action (a category is no task by itself, and
	 * nothing silently leaves the view), 6 a response to check: a
	 * message of a known contact without an AI result and without an answer (missingReply()) that waited one working day
	 * (responseSince()); "reply overdue" stays for a reply people or the AI found to be needed, or a deadline passed. 7
	 * to check: a check that failed or needs a person (attachment only, unreadable) without an earlier result, an unclear
	 * result, an unread message without a result: also an automatic notification or a mailing list without attachments
	 * (headers never prove that nothing is to be done), except suspected spam, a routine series and earlier unread ones of a
	 * series (representatives()); and an unread notification or list message that answers an own message, comes from a
	 * sender the mailbox answered or from a known contact (business()), and an unread notice of a security event of an
	 * account (security(): a new sign-in, a warning, a locked or changed access; never a code or link asked for), also after a result that found nothing to do, or is
	 * advertising by the AI that answers an own message; the other signs only keep it out of "all" when tidying up. Mass mail is never ranked lower only because no check exists.
	 */
	private function rank(DateTimeZone $zone, bool $fold = true): string
	{
		$ai = $this->aiResult();
		// Its need of a reply is listed with a later message of the other side that asks one (followed()), unless it has more.
		$followed = $fold ? $this->followed() : '0 = 1';
		$today = $this->db->quote(Mail_Service_Deadline::now()->setTimezone($zone)->format('Y-m-d'));
		$action = $this->db->quoteInto('ait.category IN (?)', self::ACTION_CATEGORIES);
		$unread = 'COALESCE(r.seen, m.seenatimport) = 0';
		$standing = ($reps = $this->representatives()) ? $this->db->quoteInto('m.id IN (?)', $reps) : '0 = 1';
		$files = self::files();
		$declared = "(COALESCE(m.bulkkind, '') IN ('list', 'auto', 'spam') AND $files = 0)";
		$advert = '(' . $this->advert() . ' AND NOT ' . $this->answers() . ')';
		// Mass mail is no request of a shared mailbox merely because it arrived there (open without anybody's action).
		$mass = "($declared OR $advert)";
		$people = "m.mark <=> 'keep' OR m.mark <=> 'important' OR " . implode(' OR ', $this->bound());
		$idle = $this->idle();
		// The kinds of the response the AI read (since instruction version 5; none, as before it, ranks as before): a written
		// reply or a call back waits for us (3); another action, or internal work without a written reply, is work (4), also
		// after a reply was sent, which closes no action.
		$kind = static fn(string $kind) => "FIND_IN_SET('$kind', ait.replykind) > 0";
		$work = '(' . $kind('handlung') . ' OR ' . $kind('intern') . ' AND NOT ' . $kind('schriftlich') . ')';
		$asked = "(COALESCE(ait.replykind, '') = '' OR " . $kind('schriftlich') . ' OR ' . $kind('rueckruf') . ')';
		$followup = self::followup();
		// Work by the kinds, by the AI category alone before version 5, a team request, the mark important or a deadline people
		// confirmed (4); an AI deadline by its window.
		// Open on its arrival in a shared mailbox (nobody set it, workby empty) is no request where the AI read that nothing is
		// to be done (idle()); a person's decision (taken up, reopened, released, a deadline, important) always is.
		$worked = "($ai AND ($action AND ait.replykind IS NULL OR $work) OR b.type = 'shared' AND m.workstate IN ('open', 'progress') AND NOT (($mass OR $idle) AND m.workby IS NULL) OR m.mark = 'important'"
			. ' OR mf.deadlineset <=> 1 AND mf.deadline IS NOT NULL)';
		$urgent = "WHEN $ai AND ait.priority = 'dringend' THEN 2 WHEN " . $this->unclarified() . ' THEN 7';
		$reply = "$ai AND ait.reply = 'ja' AND $asked AND " . $this->replied() . " = ''";
		// The AI deadline once (window()): 1 due, its day passed while people decided nothing about the matter (a period that
		// ended on a result that asks something ended before now), 5 the same with a follow-up people set after today (one
		// today or past is due by peopleDue()); 7 to check, it ended and asks nothing (expired()), 9 the same where a person
		// marked the message as important, took it up or follows it up (open on its arrival in a shared mailbox is nobody's
		// action, bound()); 3 a later day; 0 none.
		$passed = "IF($followup IS NULL, 1, 5)";
		$window = $this->window($zone, "IF(NOT (m.mark <=> 'important' OR " . $this->bound()['work'] . " OR $followup IS NOT NULL), 7, 9)", "IF(mf.need IS NULL, $passed, 3)",
			"IF(ait.duedate <= $today AND mf.need IS NULL, $passed, IF(ait.duedate IS NULL, 0, 3))", '0');
		return '(CASE WHEN ' . $this->done() . ' OR ' . $this->tidied() . ' THEN 0'
			. " WHEN $advert AND NOT ($people) THEN 0"
			. ' WHEN ' . $this->peopleDue($zone) . ' THEN 1'
			. " WHEN mf.need = 'waiting' THEN IF(" . $this->answered() . ', 3, 5)'
			. " WHEN mf.need = 'reply' THEN 3 WHEN mf.need = 'internal' THEN 4"
			// Then the AI deadline, urgency and what is unclear; with a later day of its own a message is work (4).
			. " ELSE COALESCE(CASE $window WHEN 1 THEN 1 WHEN 5 THEN 5 WHEN 7 THEN 7 WHEN 3 THEN (CASE $urgent WHEN $reply THEN 3 ELSE 4 END) WHEN 0 THEN (CASE $urgent END) END,"
			. " CASE WHEN $reply THEN (CASE WHEN $worked OR $followup IS NOT NULL OR ait.category = 'Unklar' OR ait.priority = 'unklar' THEN 3 WHEN $followed THEN 0 ELSE 3 END)"
			. " WHEN $worked THEN 4"
			. " WHEN $ai AND ait.reply = 'ja' OR $followup IS NOT NULL THEN 5"
			// Since version 5 a business category alone is no task: to check, unless something above made it one.
			. " WHEN $ai AND $action THEN 7"
			. ' WHEN ' . $this->response($zone) . " THEN IF($followed, 0, 6)"
			. ' WHEN ' . $this->aiExpected() . " AND ait.state IN ('failed', 'manual') AND ait.checked IS NULL THEN 7"
			. " WHEN $ai AND (ait.category = 'Unklar' OR ait.priority = 'unklar' OR ait.reply = 'unklar') THEN 7"
			. " WHEN $unread AND NOT (m.bulkkind <=> 'spam' AND $files = 0) AND (" . $this->business() . " IN ('delivery', 'case', 'answer', 'correspondence', 'contact', 'company') OR " . $this->security()
			. " OR NOT $ai AND NOT (COALESCE(m.bulkkind, '') IN ('auto', 'list') AND $files = 0 AND NOT $standing)) THEN 7 ELSE 0 END) END)";
	}

	/**
	 * Unread automatic notifications and list messages without attachments (Auto-Submitted, auto-reply headers, a mailing
	 * list) that stand for their series under "to check": per series (its list, else its sender, in its mailbox) the newest
	 * such message in the INBOX, unless the series is routine for this user: they read at least ROUTINE_SEEN of its messages
	 * of the last ROUTINE_DAYS (any folder) and none of those led to something (no matter or reminder, no mark, no request a
	 * person took, no assignment, no AI result asking for work). So a series fills the open view with one message, not all
	 * of them, and one that never mattered stays out; what people did with it decides, never its headers alone. Every
	 * message stays in the list, among the unread and in the tidy group of its series. One grouped read of the user's
	 * mailboxes for all views of this model (one request), not one per message. @return list<int>
	 */
	private function representatives(): array
	{
		if ($this->representatives !== null) return $this->representatives;
		$since = $this->db->quote(gmdate('Y-m-d H:i:s', Mail_Service_Deadline::now()->getTimestamp() - self::ROUTINE_DAYS * 86400));
		$action = $this->db->quoteInto('a.category IN (?)', self::ACTION_CATEGORIES);
		// Kept ("Behalten"): a person decided a message of the series is no mass mail.
		$led = "(COALESCE(m.mark, '') IN ('important', 'keep') OR m.workby IS NOT NULL OR EXISTS (SELECT 1 FROM mailfollow f WHERE f.clientid = m.clientid AND f.mailmessageid = m.id AND f.userid IN (0, " . $this->userId . '))'
			. ' OR EXISTS (SELECT 1 FROM mailmessagelink l WHERE l.clientid = m.clientid AND l.mailmessageid = m.id)'
			. " OR EXISTS (SELECT 1 FROM mailai a WHERE a.clientid = m.clientid AND a.mailmessageid = m.id AND a.checked IS NOT NULL AND (a.priority = 'dringend' OR a.reply = 'ja' OR $action)))";
		$candidate = "(COALESCE(r.seen, m.seenatimport) = 0 AND " . self::files() . " = 0 AND (m.folder = 'INBOX' OR m.folder IS NULL) AND m.serverremoved IS NULL AND m.serverdeleted IS NULL"
			. " AND NOT (m.mark <=> 'done') AND NOT (m.workstate <=> 'done'))";
		// The latest by receipt as the list orders it (a retrieval may store the newest first), the ID only between equal times.
		$latest = "SUBSTRING_INDEX(MAX(IF($candidate, CONCAT(COALESCE(m.receivedutc, ''), '#', LPAD(m.id, 20, '0')), NULL)), '#', -1)";
		$series = $this->db->select()->from(['m' => 'mailmessage'], ['rep' => new Zend_Db_Expr($latest)])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where($this->visible())->where("m.bulkkind IN ('auto', 'list')")
			->where("m.receivedutc >= $since OR $candidate")
			->group(['m.mailboxid', 'm.bulkkind', new Zend_Db_Expr("COALESCE(m.bulkkey, CONCAT('from:', LOWER(COALESCE(m.fromaddress, ''))))")])
			->having('rep IS NOT NULL')->having("NOT (SUM(m.receivedutc >= $since AND COALESCE(r.seen, m.seenatimport) = 1) >= " . self::ROUTINE_SEEN
				. " AND SUM(m.receivedutc >= $since AND $led) = 0)");
		return $this->representatives = array_map('intval', $this->db->fetchCol($series));
	}

	// The AI named a deadline of message m without a certain day, or left one out as unsafe, and nobody confirmed or removed it.
	private function unclarified(): string
	{
		return '(NOT (mf.deadlineset <=> 1) AND ' . $this->aiResult() . " AND ait.duedate IS NULL AND (ait.deadline <> '' OR FIND_IN_SET('deadline', ait.omitted) > 0))";
	}

	/**
	 * Tidy-up kind of message m, NULL when it is no candidate. A person's tidy mark decides first, unless people work on the
	 * message (bound()). Otherwise only declared features of the message and its stored AI result count, never the sender
	 * alone: suspected spam (the receiving server's spam flag), automatic notifications (Auto-Submitted), newsletters (a
	 * mailing list) and advertising (AI category). Never: what holds() names (marks, bound ones, a check still on its way,
	 * an AI result that names business, urgency, a reply, or a deadline no person confirmed or removed that is not the one
	 * of advertising (advert())). The other doubts keep a candidate in its group, to be checked (tidyDoubt()). A long summary or
	 * next step left out, or a matter emptied again, keeps nothing. tidyHold() names the reason in the same order;
	 * tidyPossible() what a candidate requires at least.
	 */
	private function tidyKind(): string
	{
		$kind = "WHEN m.bulkkind = 'spam' THEN 'spam' WHEN m.bulkkind = 'auto' THEN 'auto'";
		return '(CASE WHEN ' . $this->tidied() . " THEN (CASE $kind ELSE 'news' END)"
			. ' WHEN ' . implode(' OR ', array_keys($this->holds())) . " THEN NULL $kind WHEN m.bulkkind = 'list' THEN 'news'"
			. ' WHEN ' . $this->aiResult() . " AND ait.category = 'Werbung' THEN 'news' END)";
	}

	// What tidyKind() requires at least, on the message's own columns: a tidy mark, declared mass mail or an AI result of
	// advertising. start() looks up the group and the doubts of a candidate only then.
	private function tidyPossible(): string
	{
		return "(m.mark <=> 'tidy' OR m.bulkkind IN ('spam', 'auto', 'list') OR ait.category <=> 'Werbung')";
	}

	// Advertising the AI asks nothing for: no reply and not urgent, or unclear; its deadline (the end of an offer?) is a
	// doubt, never a hold. A reply asked for and urgency keep it out before (holds()), a deadline a person confirmed too.
	private function advert(): string
	{
		return '(' . $this->aiResult() . " AND ait.category = 'Werbung' AND ait.reply IN ('nein', 'unklar') AND ait.priority IN ('normal', 'unklar'))";
	}

	// Which fields of the stored AI result of m the AI left unclear (reply, priority), named with a doubt; NULL for none.
	private function tidyUnclear(): string
	{
		return '(CASE WHEN ' . $this->aiResult() . " THEN NULLIF(CONCAT_WS(',', IF(ait.reply = 'unklar', 'reply', NULL), IF(ait.priority = 'unklar', 'priority', NULL)), '') END)";
	}

	/** Conditions that keep message m out of the tidy-up suggestions, each with its reason (TIDY_HOLDS), in order. @return array<string, string> */
	private function holds(): array
	{
		$ai = $this->aiResult();
		$bound = $this->bound();
		return ["m.mark <=> 'keep'" => 'keep', "m.mark <=> 'important'" => 'important', "($bound[work])" => 'work', "($bound[link])" => 'link', "($bound[matter])" => 'matter', $this->conversation() => 'case',
			// A check still on its way is never tidied before its result.
			"(ait.checked IS NULL AND ait.state IN ('queued', 'waiting', 'running'))" => 'pending',
			"($ai AND " . $this->db->quoteInto('ait.category IN (?))', array_values(array_diff(self::KEEP_CATEGORIES, ['Unklar']))) => 'business',
			"($ai AND ait.priority = 'dringend')" => 'urgent', "($ai AND ait.reply = 'ja')" => 'reply',
			// The AI's deadline counts until a person confirmed or removed it; that of advertising is a doubt (tidyDoubt()).
			"($ai AND ait.deadline <> '' AND NOT (mf.deadlineset <=> 1) AND NOT " . $this->advert() . ')' => 'deadline'];
	}

	/**
	 * Why a candidate (tidyKind() not NULL) is to be checked before it is moved (TIDY_DOUBTS), in order; NULL when it is
	 * clear and goes with "all" of its list. A person's tidy mark has no doubt. Files: images of IMAGE_TYPES only are clear,
	 * a document or any other part (no or another type, an extension of another type, a part not stored) is a doubt. Then
	 * a notice about an account or its security (account()), whatever the AI found and before a release of its series; then
	 * the deadline of advertising (advert()) or a deadline left out that no person confirmed, an unclear result, and a sign
	 * of business of a notification or list message (business()): its headers alone never make it part of "all". Only fields
	 * the rule of the kind reads count: a newsletter recognized by its header and nothing else needs no AI result.
	 */
	private function tidyDoubt(): string
	{
		$ai = $this->aiResult();
		$type = 'LOWER(a.contenttype)';
		$extension = "IF(LOCATE('.', a.filename) > 0, LOWER(SUBSTRING_INDEX(a.filename, '.', -1)), '')";
		$image = [];
		foreach (self::IMAGE_TYPES as $mime => $extensions) $image[] = $this->db->quoteInto("$type = ?", $mime) . $this->db->quoteInto(" AND $extension IN ('', ?)", $extensions);
		$document = $this->db->quoteInto("$type IN (?)", self::DOCUMENT_TYPES);
		foreach (self::DOCUMENT_PREFIXES as $prefix) $document .= $this->db->quoteInto(" OR $type LIKE ?", $prefix . '%');
		$files = '(SELECT COALESCE(MIN(CASE WHEN ' . $document . " THEN 'document' WHEN NOT ((" . implode(') OR (', $image) . ")) THEN 'filetype' END), IF(COUNT(*) < m.attachmentcount, 'filetype', NULL))"
			. ' FROM mailattachment a WHERE a.clientid = m.clientid AND a.mailmessageid = m.id)';
		return '(CASE WHEN ' . $this->tidied() . ' THEN NULL ELSE COALESCE(IF(' . self::files() . " > 0, $files, NULL), CASE WHEN " . $this->account() . " THEN 'account'"
			. " WHEN $ai AND ait.deadline <> '' AND NOT (mf.deadlineset <=> 1) THEN 'deadline' WHEN $ai AND FIND_IN_SET('deadline', ait.omitted) > 0 AND NOT (mf.deadlineset <=> 1) THEN 'omitted'"
			. " WHEN $ai AND (ait.category = 'Unklar' OR ait.priority <> 'normal' OR ait.reply <> 'nein') THEN 'unclear' END, " . $this->business() . ') END)';
	}

	// m names an account or its security (Mail_Service_Language::ACCOUNT) in its subject or the start of its text (ACCOUNT_TEXT
	// characters of the search text, recipients first): mass mail by its headers or advertising by the AI, it is checked one
	// by one, as a list sends such notices too. Not for suspected spam, whose senders are forged as a rule.
	private function account(): string
	{
		$words = '(*UCP)\\b(?:' . Mail_Service_Language::any(Mail_Service_Language::ACCOUNT) . ')\\b';
		return "(NOT (m.bulkkind <=> 'spam') AND LOWER(CONCAT_WS(' ', m.subject, LEFT(m.searchtext, " . self::ACCOUNT_TEXT . '))) REGEXP ' . $this->db->quote($words) . ')';
	}

	// m names a security event of an account (Mail_Service_Language::SECURITY: a new sign-in, a warning, a locked or changed
	// access), never a code or link asked for, in its subject or the start of its text; not for suspected spam. Unread, it
	// is to check whatever the AI read (rank()): whether the sign-in or change was ours only a person knows.
	private function security(): string
	{
		$words = '(*UCP)\\b(?:' . Mail_Service_Language::any(Mail_Service_Language::SECURITY) . ')\\b';
		return "(NOT (m.bulkkind <=> 'spam') AND LOWER(CONCAT_WS(' ', m.subject, LEFT(m.searchtext, " . self::ACCOUNT_TEXT . '))) REGEXP ' . $this->db->quote($words) . ')';
	}

	// m names a failure or standstill in its own words (Mail_Service_Language::FAILURE) in its subject or the start of its
	// text, and nothing that says it is over or not urgent (CLEARED): a cautious sign for a message without an AI result,
	// never for mass mail by its headers or an own message. It only leads its rank of work or to check, with its reason
	// (openfront); it changes no rank, is never urgent and never among the first matters.
	private function outage(): string
	{
		$text = "LOWER(CONCAT_WS(' ', m.subject, LEFT(m.searchtext, " . self::ACCOUNT_TEXT . ')))';
		$words = fn(array $table) => $this->db->quote('(*UCP)\\b(?:' . Mail_Service_Language::any($table) . ')\\b');
		return '(NOT ' . $this->aiResult() . " AND COALESCE(m.bulkkind, '') NOT IN ('list', 'auto', 'spam') AND NOT (m.fromaddress <=> b.address)"
			. " AND $text REGEXP " . $words(Mail_Service_Language::FAILURE) . " AND NOT $text REGEXP " . $words(Mail_Service_Language::CLEARED) . ')';
	}

	// m is urgent by its AI result: on the same day it comes first (openhaste).
	private function urgent(): string
	{
		return '(' . $this->aiResult() . " AND ait.priority = 'dringend')";
	}

	/**
	 * The first stored sign that an automatic notification or list message m may be business, which its headers never
	 * outweigh (TIDY_DOUBTS, in order); NULL for none, for other messages and suspected spam (its senders are forged as a
	 * rule), and when the AI found advertising or more than "nothing to do" (holds() and the other doubts name that), except
	 * advertising the AI asks nothing for (advert()) of any message but spam that answers an own message: the AI's reading
	 * alone never makes a reply in a conversation part of "all" (answer). The signs: a reply in a conversation of which a
	 * message is assigned or has a matter (conversation(), also a hold), a reply to an own message (answers()), a sender the mailbox answered before (answeredSenders()), a known contact before a
	 * check (known()) or a sender from the company of one (companySender()), a series of which a message led to something (ledSeries()), an AI result Sonstiges without reply,
	 * urgency or deadline asked, or no AI result and a series that is not routine for this user (routineSeries()): what only
	 * its headers name goes with "all" only when the user read such messages before or a person released these very messages
	 * of the series (mark release, keepGroup()); later ones of the series are to check again. The lists are subqueries of their own,
	 * read once for each query and looked up by key.
	 */
	private function business(): string
	{
		$ai = $this->aiResult();
		[$sent, $own] = $this->answeredSenders();
		$sender = 'CONVERT(' . self::sender() . ' USING utf8mb4)';
		$series = 'CONVERT(' . self::series() . ' USING utf8mb4)';
		return "(CASE WHEN m.bulkkind <=> 'spam' THEN NULL WHEN m.deliveryreport IN ('failed', 'partial', 'delayed') AND " . $this->reportsOwn() . " THEN 'delivery' WHEN " . $this->advert() . ' AND ' . $this->answers() . " THEN 'answer'"
			. " WHEN COALESCE(m.bulkkind, '') NOT IN ('auto', 'list') OR $ai AND NOT (ait.category = 'Sonstiges' AND ait.priority = 'normal' AND ait.reply = 'nein') THEN NULL"
			. ' WHEN ' . $this->conversation() . " THEN 'case' WHEN " . $this->answers() . " THEN 'answer' WHEN $sender IN ($sent) OR $sender IN ($own) THEN 'correspondence'"
			. " WHEN NOT $ai AND " . $this->knownSender() . " THEN 'contact' WHEN NOT $ai AND " . $this->companySender() . " THEN 'company'"
			. " WHEN $series IN (" . $this->ledSeries() . ") THEN 'series' WHEN $ai THEN 'notadvert' WHEN $series NOT IN (" . $this->routineSeries() . ") AND NOT (m.mark <=> 'release') THEN 'unchecked' END)";
	}

	// m replies in a conversation of its mailbox of which a message is assigned to a record or has an active matter of the
	// team or of this user (bound()): by its In-Reply-To, or the first or last of its References, as answers().
	private function conversation(): string
	{
		return '(COALESCE(m.inreplyto, m.threadreferences) IS NOT NULL AND EXISTS (SELECT 1 FROM mailmessage cm WHERE cm.clientid = m.clientid AND cm.mailboxid = m.mailboxid'
			. ' AND cm.messageid IN ' . self::referenced('m') . ' AND (EXISTS (SELECT 1 FROM mailmessagelink cl WHERE cl.clientid = cm.clientid AND cl.mailmessageid = cm.id)'
			. ' OR EXISTS (SELECT 1 FROM mailfollow cf WHERE cf.clientid = cm.clientid AND cf.mailmessageid = cm.id' . $this->db->quoteInto(' AND cf.userid IN (0, ?)', $this->userId)
			. ' AND (cf.need IS NOT NULL OR cf.deadlineset <=> 1 AND cf.deadline IS NOT NULL OR cf.followup IS NOT NULL)))))';
	}

	// The message IDs a message $alias refers to: its In-Reply-To, the first (where the conversation began) and last of its References.
	public static function referenced(string $alias): string
	{
		return "($alias.inreplyto, SUBSTRING_INDEX($alias.threadreferences, ' ', 1), SUBSTRING_INDEX($alias.threadreferences, ' ', -1))";
	}

	// m refers to a message of its mailbox from the mailbox's own address, or to one sent from it through DEWAWI: by its
	// In-Reply-To, or the first (where the conversation began) or last of its References. Index lookups of these only.
	private function answers(): string
	{
		$ids = self::referenced('m');
		return "(COALESCE(m.inreplyto, m.threadreferences) IS NOT NULL AND (EXISTS (SELECT 1 FROM mailmessage am WHERE am.clientid = m.clientid AND am.mailboxid = m.mailboxid"
			. " AND am.messageid IN $ids AND am.fromaddress <=> b.address) OR EXISTS (SELECT 1 FROM mailsend sa WHERE sa.clientid = m.clientid AND sa.mailboxid = m.mailboxid"
			. " AND sa.messageid IN $ids AND sa.state IN ('accepted', 'partial'))))";
	}

	// m is a delivery report naming (deliveryfor) a message of its mailbox from the mailbox's own address or one sent from it
	// through DEWAWI; a report naming any other message may be forged (backscatter) and only carries its badge.
	private function reportsOwn(): string
	{
		return "(m.deliveryfor IS NOT NULL AND (EXISTS (SELECT 1 FROM mailmessage dm WHERE dm.clientid = m.clientid AND dm.mailboxid = m.mailboxid AND dm.messageid = m.deliveryfor"
			. " AND dm.fromaddress <=> b.address) OR EXISTS (SELECT 1 FROM mailsend ds WHERE ds.clientid = m.clientid AND ds.mailboxid = m.mailboxid AND ds.messageid = m.deliveryfor"
			. " AND ds.state IN ('accepted', 'partial'))))";
	}

	// The series of a notification or list message $alias in its mailbox, as representatives() groups them, and its sender.
	private static function series(string $alias = 'm'): string
	{
		return "CONCAT($alias.mailboxid, ' ', $alias.bulkkind, ' ', COALESCE($alias.bulkkey, CONCAT('from:', LOWER(COALESCE($alias.fromaddress, '')))))";
	}

	private static function sender(string $alias = 'm'): string
	{
		return "CONCAT($alias.mailboxid, ' ', LOWER(COALESCE($alias.fromaddress, '')))";
	}

	// The messages of this user's mailboxes, as $alias with its mailbox b, joined to $join.
	private function mine(string $alias, string $join = ''): string
	{
		return "mailmessage $alias JOIN mailbox b ON b.clientid = $alias.clientid AND b.id = $alias.mailboxid AND b.deleted = 0"
			. " JOIN mailboxuser mu ON mu.clientid = $alias.clientid AND mu.mailboxid = $alias.mailboxid AND mu.userid = " . (int)$this->userId . " $join WHERE $alias.clientid = " . (int)$this->clientId;
	}

	// The series (series()) of notifications and list messages of which a message this user sees led to something: kept
	// or marked important, taken, assigned, a matter or reminder, an AI result of business, urgency or a reply, answered.
	private function ledSeries(): string
	{
		$keep = $this->db->quoteInto('a.category IN (?)', array_values(array_diff(self::KEEP_CATEGORIES, ['Unklar'])));
		return 'SELECT CONVERT(' . self::series() . ' USING utf8mb4) FROM ' . $this->mine('m') . " AND m.bulkkind IN ('auto', 'list') AND " . $this->visible()
			. " AND (COALESCE(m.mark, '') IN ('important', 'keep') OR m.workby IS NOT NULL OR EXISTS (SELECT 1 FROM mailfollow f WHERE f.clientid = m.clientid AND f.mailmessageid = m.id AND f.userid IN (0, " . (int)$this->userId . '))'
			. ' OR EXISTS (SELECT 1 FROM mailmessagelink l WHERE l.clientid = m.clientid AND l.mailmessageid = m.id)'
			. " OR EXISTS (SELECT 1 FROM mailai a WHERE a.clientid = m.clientid AND a.mailmessageid = m.id AND a.checked IS NOT NULL AND (a.priority = 'dringend' OR a.reply = 'ja' OR $keep))"
			. ' OR ' . self::replied() . " > '')";
	}

	// The series (series()) that are routine for this user, as representatives() counts them: at least ROUTINE_SEEN of
	// their messages of the last ROUTINE_DAYS read. One that led to something is named before (ledSeries()).
	private function routineSeries(): string
	{
		$since = $this->db->quote(gmdate('Y-m-d H:i:s', Mail_Service_Deadline::now()->getTimestamp() - self::ROUTINE_DAYS * 86400));
		return 'SELECT CONVERT(' . self::series() . ' USING utf8mb4) FROM ' . $this->mine('m', 'LEFT JOIN mailmessageuser r ON r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ' . (int)$this->userId)
			. " AND m.bulkkind IN ('auto', 'list') AND m.receivedutc >= $since AND COALESCE(r.seen, m.seenatimport) = 1 AND " . $this->visible()
			. ' GROUP BY ' . self::series() . ' HAVING COUNT(*) >= ' . self::ROUTINE_SEEN;
	}

	// The senders (sender()) the mailbox answered: through DEWAWI, and from its own address referring to their message.
	/** @return array{0: string, 1: string} */
	private function answeredSenders(): array
	{
		$sender = 'SELECT CONVERT(' . self::sender('p') . ' USING utf8mb4) FROM ';
		return [$sender . $this->mine('p', "JOIN mailsend s ON s.clientid = p.clientid AND s.sourceid = p.id AND s.kind IN ('reply', 'replyall') AND s.state IN ('accepted', 'partial')"),
			$sender . $this->mine('o', 'JOIN mailmessage p ON p.clientid = o.clientid AND p.mailboxid = o.mailboxid AND p.messageid = o.inreplyto') . ' AND o.fromaddress = b.address'];
	}

	// What made message m a tidy-up suggestion (tidyKind() not NULL): a person's mark, the spam flag, the notification or
	// list headers, or the AI category.
	private function tidyBasis(): string
	{
		return '(CASE WHEN ' . $this->tidied() . " THEN 'manual' WHEN m.bulkkind = 'spam' THEN 'spam' WHEN m.bulkkind = 'auto' THEN 'auto' WHEN m.bulkkind = 'list' THEN 'list' ELSE 'ai' END)";
	}

	/**
	 * Why a message of m's list that looks like mass mail (declared features, AI advertising, a tidy mark, or only an
	 * unsubscribe link) is not suggested for tidying (TIDY_HOLDS); NULL for other messages, own ones and suggestions.
	 */
	private function tidyHold(): string
	{
		$ai = $this->aiResult();
		$cases = '';
		foreach ($this->holds() as $condition => $hold) $cases .= " WHEN $condition THEN '$hold'";
		return "(CASE WHEN m.fromaddress <=> b.address OR NOT (m.mark <=> 'tidy' OR COALESCE(m.bulkkind, '') IN ('spam', 'auto', 'list', 'unsub') OR $ai AND ait.category = 'Werbung')"
			. ' OR ' . $this->tidyKind() . " IS NOT NULL THEN NULL$cases WHEN m.bulkkind = 'unsub' THEN 'unsub' END)";
	}

	// Key of a tidy group within its mailbox and kind: the mailing list when declared, otherwise the sender; spam is one group.
	private function tidyKey(): string
	{
		return "(CASE WHEN m.bulkkind = 'spam' THEN SHA2('spam', 256) WHEN m.bulkkind = 'list' AND m.bulkkey IS NOT NULL THEN CONVERT(m.bulkkey USING utf8mb4)"
			. " ELSE SHA2(CONCAT('from:', LOWER(COALESCE(m.fromaddress, ''))), 256) END)";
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

	/**
	 * One page of the list. With an anchor (anchor(): the sort key of the last row shown for the next page, of the first one
	 * for the page before) the page continues exactly there, so messages that arrived or left meanwhile (a move of single rows
	 * without reload) neither repeat nor skip a row; the page number is then only its label. Without one, or when nothing
	 * follows the anchor any more, the page number counts. next and previous are the anchors of the neighbouring pages.
	 * $without are the first matters the start view shows above its list (first()): they stay in its number (total) but no
	 * page lists them (above: how many), so each message stands once over the pages.
	 * @param ?array{0: string, 1: list<?string>} $anchor ['after'|'before', key values]
	 * @param list<int> $without
	 * @return array{rows: list<array>, total: int, above: int, page: int, pages: int, next: ?string, previous: ?string}
	 */
	public function messages(?int $mailboxId, int $page, array $filter = [], ?DateTimeZone $zone = null, ?array $folder = null, ?array $anchor = null, array $without = []): array
	{
		$select = $this->scoped($mailboxId, $folder, $filter, $zone ??= new DateTimeZone('UTC'));
		$total = $this->count($select);
		if ($without) $select->where('m.id NOT IN (?)', array_map('intval', $without));
		$size = $this->pageSize;
		$pages = max(1, (int)ceil(max(0, $total - count($without)) / $size));
		$page = min(max(1, $page), $pages);
		$open = ($filter['view'] ?? '') === 'open';
		$rows = $anchor !== null && $page > 1 ? $this->rows(clone $select, $zone, $open, $filter, $size + 1, 0, $anchor) : [];
		if ($rows) {
			$more = count($rows) > $size;
			$rows = array_slice($rows, 0, $size);
			if ($anchor[0] === 'before') $rows = array_reverse($rows);
			[$hasNext, $hasPrevious] = $anchor[0] === 'after' ? [$more, true] : [true, $more];
		} else {
			$rows = $this->rows($select, $zone, $open, $filter, $size, ($page - 1) * $size);
			[$hasNext, $hasPrevious] = [$page < $pages, $page > 1];
		}
		// The place of each row of the open view, which its message carries as pos to name the next open one (nextOpen()).
		if ($open) foreach ($rows as &$row) $row['position'] = $this->pageKey($row, true, $filter);
		unset($row);
		return ['rows' => $rows, 'total' => $total, 'above' => count($without), 'page' => $page, 'pages' => $pages, 'next' => $hasNext ? $this->pageKey(end($rows) ?: null, $open, $filter) : null,
			'previous' => $hasPrevious && $page > 2 ? $this->pageKey($rows[0] ?? null, $open, $filter) : null];
	}

	/**
	 * The open message that follows the place $position (a row's position in messages(), checked by anchor()) in the open
	 * view of the list's place and filter, in its order, leaving out $current: so a message whose rank a decision changed
	 * does not change which one follows the place it was opened at. One query of the sort columns alone, with the rank
	 * computed once; null at the end of the list. Nothing is marked as read. $filter is that of an open view (filter()); with
	 * first (the first matters of the start view, context()) in their order and among ranks 1 to 3 only, as first() lists them;
	 * with undecided (context()) only a message nobody decided about (decided()). Without $position from the list's start.
	 * @return ?array{id: int, subject: ?string, position: string}
	 */
	public function nextOpen(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, ?array $position, ?int $current): ?array
	{
		$first = !empty($filter['first']);
		$select = $this->scoped($mailboxId, $folder, $filter, $zone, false)->columns(['m.id', 'm.subject', 'openrank' => new Zend_Db_Expr($this->rank($zone)), 'openai' => new Zend_Db_Expr('NOT ' . $this->peopleDue($zone)),
			'opennone' => new Zend_Db_Expr('(' . self::followup() . ' IS NULL AND ' . $this->deadline($zone) . ' IS NULL)'), 'opendue' => new Zend_Db_Expr($this->due($zone)), 'sortreceived' => 'm.receivedutc',
			'openurgent' => new Zend_Db_Expr($this->urgent())] + ($first ? ['openpast' => new Zend_Db_Expr($this->passed($zone))] : ['opensign' => new Zend_Db_Expr($this->outage())]))
			->having($first ? 'openrank BETWEEN 1 AND 3' : 'openrank > 0')->order($this->ordered(true, $filter, false))->limit(1);
		if ($position !== null) $select->having($this->beyond(['after', $position], $filter, true));
		if (!$first && !empty($filter['undecided'])) $select->where('NOT ' . $this->decided());
		if ($current !== null) $select->where('m.id <> ?', $current);
		$row = $this->db->fetchRow($select);
		return $row ? ['id' => (int)$row['id'], 'subject' => $row['subject'], 'position' => $this->pageKey($row, true, $filter)] : null;
	}

	/**
	 * The first open message nobody decided about (decided()) in the open view of the list's place and filter, in its order,
	 * leaving out $current: where the way without a decision starts (undecided, context()). One query as nextOpen().
	 * @return ?array{id: int, subject: ?string, position: string}
	 */
	public function firstUndecided(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, ?int $current): ?array
	{
		return $this->nextOpen($mailboxId, $folder, ['view' => 'open', 'first' => false, 'undecided' => true] + $filter, $zone, null, $current);
	}

	// The anchor of a row for the neighbouring page (anchor()): digits per sort column, '-' for an empty day. A computed order
	// (openfirst, openfront, openhaste: SORT_COLUMNS) is computed from the columns it is made of, as the query computes it.
	private function pageKey(?array $row, bool $open, array $filter): ?string
	{
		$value = static fn(string $alias) => match ($alias) {
			'openfirst' => match ((int)$row['openrank']) { 1 => (int)$row['openai'] ? ((int)$row['openpast'] ? 4 : 2) : 1, 2 => 3, default => 5 },
			'openfront' => (int)(in_array((int)$row['openrank'], [4, 7], true) && (int)$row['opensign']),
			'openhaste' => (int)($row['opendue'] !== null && (int)$row['openurgent']),
			default => $row[$alias] };
		return $row ? implode('.', array_map(static fn($alias) => $value($alias) === null ? '-' : preg_replace('/\D/', '', (string)$value($alias)), array_keys($this->sortKey($open, $filter)))) : null;
	}

	// The first matters with the place of each in their order, which its message carries (first=1, pos) to name the next one.
	private function placed(array $rows, array $filter): array
	{
		foreach ($rows as &$row) $row['position'] = $this->pageKey($row, true, $filter);
		return $rows;
	}

	/**
	 * Selected place of a list request: a folder this user may open (which implies its mailbox), otherwise the INBOX of one
	 * or all mailboxes; an invalid value or a folder not to be opened is not found (404).
	 * @return array{0: ?int, 1: ?array}
	 */
	public function place(array $values): array
	{
		$valid = static fn($value) => $value === null || $value === '' ? null : (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) ?: false);
		[$mailboxId, $folderId] = [$valid($values['mailbox'] ?? null), $valid($values['folder'] ?? null)];
		if ($mailboxId === false || $folderId === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$folder = $folderId !== null ? $this->folder($folderId) : null;
		return [$folder ? (int)$folder['id'] : $mailboxId, $folder];
	}

	/**
	 * List context carried from the list into a message and back: place, filter and page, validated again on each use. A
	 * place that is no longer valid (another folder, a withdrawn release) is dropped. all=1 marks the combined list of all
	 * inboxes, which has no place of its own; it only keeps the way back and never widens what a list or an action covers.
	 * pos is the place of the row a message was opened at in an open view, for the next open one (following()); first=1 with it
	 * names the first matters of the start view (first()), whose order and ranks 1 to 3 the next one then follows, and is
	 * dropped without such a place; undecided=1 with it (not with first) the way through the open view that names only
	 * messages nobody decided about (decided()), dropped in the same way. $list receives the place and filter as validated.
	 */
	public function context(array $values, ?array &$list = null): array
	{
		try { [$mailboxId, $folder] = $this->place($values); } catch (RuntimeException $exception) { [$mailboxId, $folder] = [null, null]; }
		if ($folder === null && $mailboxId !== null && !$this->member($mailboxId)) $mailboxId = null;
		$filter = self::filter($values);
		$page = filter_var($values['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 100000]]) ?: null;
		// The anchor of a later page (anchor()), only in the form the list's order accepts.
		$anchor = $page !== null ? $this->anchor($values, self::rest($filter, $folder)) : null;
		$all = ($values['all'] ?? '') === '1' && $folder === null && $mailboxId === null && ($values['folder'] ?? '') === '' && ($values['mailbox'] ?? '') === '';
		// The ERP object a message was opened from, shown as way back only when the user may see it, and its history page.
		['origin' => $origin, 'back' => $back] = Mail_Service_Links::way($values);
		$first = $filter['view'] === 'open' && ($values['first'] ?? '') === '1';
		$position = $filter['view'] === 'open' && $this->anchor(['after' => $values['pos'] ?? null], ['first' => $first] + $filter) !== null ? (string)$values['pos'] : null;
		if ($first && $position !== null) $filter['first'] = true;
		elseif ($position !== null && ($values['undecided'] ?? '') === '1') $filter['undecided'] = true;
		$list = ['mailbox' => $folder ? null : $mailboxId, 'folder' => $folder, 'filter' => $filter];
		return array_filter(['folder' => $folder ? (int)$folder['folderid'] : null, 'mailbox' => $folder ? null : $mailboxId, 'all' => $all ? '1' : null, 'q' => $filter['q'], 'unread' => $filter['unread'] ? '1' : null,
			'attachments' => $filter['attachments'] ? '1' : null, 'unanswered' => $filter['unanswered'] ? '1' : null, 'unlinked' => $filter['unlinked'] ? '1' : null, 'removed' => $filter['removed'] ? '1' : null, 'from' => $filter['from'], 'to' => $filter['to'],
			'sender' => $filter['sender'], 'recipient' => $filter['recipient'], 'linked' => $filter['linked'], 'object' => $filter['object'], 'followup' => $filter['followup'] ? '1' : null,
			'marked' => $filter['marked'] ? '1' : null, 'worker' => $filter['worker'], 'work' => $filter['work'], 'aiurgent' => $filter['aiurgent'] ? '1' : null, 'aireply' => $filter['aireply'] ? '1' : null, 'aicategory' => $filter['aicategory'], 'aistate' => $filter['aistate'], 'prepared' => $filter['prepared'] ? '1' : null, 'view' => $filter['view'],
			'first' => !empty($filter['first']) ? '1' : null, 'undecided' => !empty($filter['undecided']) ? '1' : null, 'since' => $filter['since'] ? '1' : null, 'rank' => $filter['rank'], 'group' => $filter['group'], 'page' => $page, 'pos' => $position, 'origin' => $origin, 'back' => $back]
			+ ($anchor !== null ? [$anchor[0] => (string)$values[$anchor[0]]] : []),
			static fn($value) => $value !== null && $value !== '');
	}

	/**
	 * The open message after the place a message was opened at in an open view of the list (pos, nextOpen()):
	 * only a message of that list, as it is now; false at its end, null without such a place.
	 * @return array{id: int, subject: ?string, position: string}|false|null
	 */
	public function following(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, string $position, ?int $current): array|false|null
	{
		$anchor = $filter['view'] === 'open' ? $this->anchor(['after' => $position], $filter) : null;
		return $anchor !== null ? ($this->nextOpen($mailboxId, $folder, $filter, $zone, $anchor[1], $current) ?? false) : null;
	}

	/**
	 * An anchor of a list request (after or before: the key of messages() next or previous), checked against the list's order:
	 * digits per sort column, '-' for an empty day. Anything else is no anchor, and the page number counts.
	 * @return ?array{0: string, 1: list<?string>}
	 */
	public function anchor(array $values, array $filter): ?array
	{
		$open = ($filter['view'] ?? '') === 'open';
		foreach (['after', 'before'] as $side) {
			$value = $values[$side] ?? null;
			if (!is_string($value) || $value === '') continue;
			$parts = explode('.', $value);
			$columns = $this->sortKey($open, $filter);
			if (count($parts) !== count($columns)) return null;
			$key = [];
			foreach (array_values($columns) as $index => $type) {
				$part = $parts[$index];
				$type = ltrim($type, '-');
				$key[] = match (true) {
					$part === '-' && $type === 'day' => null,
					$type === 'time' && preg_match('/^\d{14}$/D', $part) === 1 => vsprintf('%s%s%s%s-%s%s-%s%s %s%s:%s%s:%s%s', str_split($part)),
					$type === 'day' && preg_match('/^\d{8}$/D', $part) === 1 => vsprintf('%s%s%s%s-%s%s-%s%s', str_split($part)),
					$type === 'int' && preg_match('/^\d{1,10}$/D', $part) === 1 => $part,
					default => false,
				};
				if (end($key) === false) return null;
			}
			return [$side, $key];
		}
		return null;
	}

	/**
	 * The columns that order a list, as rows() orders it, with their kind (time, day, int) and direction: the open view by rank,
	 * a failure named without an AI result first in work and to check (openfront), due by people before due by the AI's
	 * deadline alone (openai), open day (none last), on the same day an urgent one first (openhaste) and receipt; its first matters
	 * (first()) put the urgent ones before those due by the AI's deadline alone, so older AI deadlines never push current
	 * deadlines, follow-ups and urgent messages out; other lists by receipt, messages without a processing state by their
	 * ID; the ID last, so the key is unique. @return array<string, string> alias => kind (a leading '-' means descending)
	 */
	private function sortKey(bool $open, array $filter): array
	{
		if ($open) return [...(empty($filter['first']) ? ['openrank' => 'int', 'openfront' => '-int'] : ['openfirst' => 'int']), 'openai' => 'int', 'opennone' => 'int', 'opendue' => 'day', 'openhaste' => '-int',
			'sortreceived' => '-time', 'id' => '-int'];
		return ($filter['work'] ?? '') === 'none' ? ['id' => '-int'] : ['sortreceived' => '-time', 'id' => '-int'];
	}

	// The condition of the rows after (or before) the anchor in the order of sortKey(): one column greater (smaller when
	// descending, the other way round before the anchor), all before it equal. An empty day only equals an empty day.
	private function beyond(array $anchor, array $filter, bool $open): string
	{
		$columns = $this->sortKey($open, $filter);
		$expression = self::SORT_COLUMNS;
		$branches = [];
		$equal = [];
		foreach (array_keys($columns) as $index => $alias) {
			$value = $anchor[1][$index];
			$descending = str_starts_with($columns[$alias], '-') !== ($anchor[0] === 'before');
			if ($value !== null) $branches[] = '(' . implode(' AND ', [...$equal, $this->db->quoteInto($expression[$alias] . ($descending ? ' < ?' : ' > ?'), $value)]) . ')';
			// quoteInto() turns NULL into '', which no empty day equals.
			$equal[] = $value === null ? $expression[$alias] . ' IS NULL' : $this->db->quoteInto($expression[$alias] . ' = ?', $value);
		}
		return '(' . implode(' OR ', $branches ?: ['0 = 1']) . ')';
	}

	// ORDER BY of a list in the order of sortKey(), reversed for the page before an anchor.
	private function ordered(bool $open, array $filter, bool $reversed): array
	{
		$expression = self::SORT_COLUMNS;
		$order = [];
		foreach ($this->sortKey($open, $filter) as $alias => $kind) {
			$column = $expression[$alias] . ((str_starts_with($kind, '-') !== $reversed) ? ' DESC' : ' ASC');
			// A computed order (openfirst) is no column name to quote.
			$order[] = str_starts_with($expression[$alias], '(') ? new Zend_Db_Expr($column) : $column;
		}
		return $order;
	}

	/** The number of messages of the list's place and filter, as messages() counts them. */
	public function total(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): int
	{
		return $this->count($this->scoped($mailboxId, $folder, $filter, $zone));
	}

	/**
	 * State of a list for its automatic update (Mail_IndexController::stateAction()): it changes when a message joins or
	 * leaves the list's place and filter (in any view, which only selects and orders from them) or when what the list shows
	 * of one changes for this user: own read state, mark, team work, the matter as people decided it, this user's own
	 * reminder, a shown AI result; and every hour, as ranks by date and time move. Colleagues' read states and private
	 * reminders never move it. A count and a digest, no contents.
	 */
	public function state(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): string
	{
		$state = $this->db->fetchRow($this->viewJoins($this->scoped($mailboxId, $folder, ['view' => '', 'rank' => '', 'group' => '', 'rest' => false] + $filter, $zone))
			->columns(['total' => new Zend_Db_Expr('COUNT(*)'), 'digest' => new Zend_Db_Expr('BIT_XOR(' . $this->digest() . ')')]));
		return $this->stateOf((int)$state['total'], (int)$state['digest'], $zone);
	}

	// The digest of a message of a list (state()): its state as the list shows it (an AI result only of a mailbox whose
	// hints are shown), 60 bits of its MD5; combined by XOR, so the digests of parts of a list combine too.
	private function digest(): string
	{
		$shown = array_map('intval', array_column(array_filter($this->db->fetchAll($this->mailboxSelect()->columns(['b.type', 'b.aimode', 'aireleased' => $this->aiReleased()])),
			fn(array $mailbox) => Mail_Service_Ai::mode($this->clientId, $mailbox) !== 'off'), 'id'));
		$ai = static fn(string $column) => $shown ? 'IF(m.mailboxid IN (' . implode(',', $shown) . "), $column, NULL)" : 'NULL';
		$row = implode(", '|', ", array_map(static fn(string $column) => "IFNULL($column, '')", ['m.id', 'm.mailboxid', 'm.folder', 'm.mark', 'm.workstate', 'm.workrevision', 'm.workuserid',
			'COALESCE(r.seen, m.seenatimport)', 'm.serverremoved', 'm.serverdeleted', 'mf.id', 'mf.revision', 'mp.id', 'mp.revision', $ai('ait.state'), $ai('ait.generation'), $ai('ait.checked')]));
		return "CAST(CONV(LEFT(MD5(CONCAT($row)), 15), 16, 10) AS UNSIGNED)";
	}

	private function stateOf(int $total, int $digest, DateTimeZone $zone): string
	{
		return implode(':', [$this->userId, $this->clientId, $total, $digest, Mail_Service_Deadline::now()->setTimezone($zone)->format('Y-m-d H')]);
	}

	private function count(Zend_Db_Select $select): int
	{
		return (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
	}

	/**
	 * The first open matters of the list's place and filter (ranks due, urgent, a reply) for the start view of the list: due
	 * by people, urgent, due by the AI's deadline alone, a reply (sortKey()); at most FIRST, without counting the rest.
	 */
	/**
	 * The day the AI read for an action passed before today (tenant time zone) while it asks no reply of us: whether the
	 * pickup, appointment or other step took place is unknown, so its state is to check (the list says so instead of the
	 * step it named) and the first matters list it after urgency. A reply or call back still owed stays overdue. A follow-up
	 * people set after today decided when to check it (rank 5 until then, rank()).
	 */
	private function passed(DateTimeZone $zone): string
	{
		$today = $this->db->quote(Mail_Service_Deadline::now()->setTimezone($zone)->format('Y-m-d'));
		return 'COALESCE(' . $this->due($zone) . " < $today AND NOT COALESCE(" . self::followup() . " > $today, 0)"
			. " AND NOT COALESCE(ait.reply <=> 'ja' OR FIND_IN_SET('schriftlich', ait.replykind) OR FIND_IN_SET('rueckruf', ait.replykind), 0), 0)";
	}

	public function first(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): array
	{
		$filter = ['view' => 'open', 'rank' => '', 'group' => '', 'first' => true] + $filter + self::filter([]);
		// The rank as computed for the row: due, urgent and a reply come first.
		return $this->placed($this->rows($this->scoped($mailboxId, $folder, $filter, $zone, false)->having('openrank BETWEEN 1 AND 3'), $zone, true, $filter, self::FIRST, 0), $filter);
	}

	/**
	 * The latest messages to tidy up of the list's place and filter (the tidy view without a group), for the start view of
	 * the list; at most TIDY_FIRST, without counting the rest (tidy() counts them).
	 */
	public function tidyFirst(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): array
	{
		$filter = ['view' => 'tidy', 'rank' => '', 'group' => ''] + $filter + self::filter([]);
		return $this->rows($this->scoped($mailboxId, $folder, $filter, $zone), $zone, false, $filter, self::TIDY_FIRST, 0);
	}

	/**
	 * The start view of an INBOX list (no view, search or other filter, first page) in one pass over its messages: one
	 * query ranks each message once and sorts it into its part of the view (own, open by rank, kind to tidy up), counts
	 * the parts and keeps per part the first open matters and the state of the list; the latest messages of the rest and
	 * to tidy up are among the newest of the place. The rows shown are then read by their IDs. The same rows, order and
	 * numbers as messages() of rest(), first(), tidyFirst(), triage(), tidy() without groups and state(), which read every
	 * message of the place again each, and only the messages these read (scoped()). The same pass answers the ten
	 * questions of the start view over every mailbox the user sees (glance(); with one mailbox open it reads all of them,
	 * the other parts count the place).
	 * @return array{list: array, first: list<array>, tidyFirst: list<array>, triage: array, tidy: array, state: string, answers: array}
	 */
	public function start(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): array
	{
		$filter = ['view' => '', 'rank' => '', 'group' => ''] + $filter + self::filter([]);
		$wide = $folder === null && $mailboxId !== null;
		$own = '(m.fromaddress <=> b.address)';
		$possible = $this->tidyPossible();
		$unchecked = Mail_Service_Ai::enabled($this->clientId) ? $this->aiExpected() . " AND (ait.id IS NULL OR ait.state = 'discarded' AND ait.checked IS NULL)" : '0';
		// Each message once: own, the rank of an open one (computed only for what can be open, openable()), the kind of one
		// to tidy up, its group and whether it is to check (only of a possible candidate), unchecked, its state and the
		// order of the first matters (first()).
		$messages = $this->viewJoins($this->scoped($wide ? null : $mailboxId, $folder, ['rest' => false] + $filter, $zone))->columns(['m.id', 'm.mailboxid', 'received' => 'm.receivedutc',
			'own' => new Zend_Db_Expr($own), 'openrank' => new Zend_Db_Expr('IF(COALESCE(' . $this->openable($zone) . ', 0), ' . $this->rank($zone) . ', 0)'), 'kind' => new Zend_Db_Expr($this->tidyKind()),
			'gkey' => new Zend_Db_Expr("IF($possible, " . $this->tidyKey() . ', NULL)'), 'doubt' => new Zend_Db_Expr("IF($own OR NOT $possible, 0, " . $this->tidyDoubt() . ' IS NOT NULL)'),
			'unchecked' => new Zend_Db_Expr($unchecked), 'digest' => new Zend_Db_Expr($this->digest()), 'openai' => new Zend_Db_Expr('NOT ' . $this->peopleDue($zone)),
			'due' => new Zend_Db_Expr($this->due($zone)), 'past' => new Zend_Db_Expr($this->passed($zone)), 'urgent' => new Zend_Db_Expr($this->urgent()), 'done' => new Zend_Db_Expr($this->done()),
			// A call back the AI read and no written reply, where people decided nothing (as phones() lists the number).
			'callback' => new Zend_Db_Expr("(mf.need IS NULL AND COALESCE(FIND_IN_SET('rueckruf', ait.replykind) > 0 AND NOT FIND_IN_SET('schriftlich', ait.replykind) > 0, 0))")]);
		$today = $this->db->quote(Mail_Service_Deadline::now()->setTimezone($zone)->format('Y-m-d'));
		// A call back (rank 3) and work the AI did not check yet (rank 4) are parts of their own for glance(); they split
		// no other part, so a group to tidy up is counted once.
		$callback = 'IF(c.openrank = 3, c.callback, 0)';
		$fresh = 'IF(c.openrank = 4, c.unchecked > 0, 0)';
		$parts = $this->db->fetchAll("SELECT c.mailboxid, c.own, c.openrank, c.kind, c.done, $callback AS callback, COUNT(*) AS total, COUNT(DISTINCT c.gkey) AS `groups`, SUM(c.doubt) AS single, SUM(c.unchecked) AS unchecked,"
			. ' MAX(c.id) AS upto, BIT_XOR(c.digest) AS digest, GROUP_CONCAT(IF(c.openrank BETWEEN 1 AND 3 AND NOT c.own, c.id, NULL) ORDER BY c.openai, c.openai AND c.past, c.due IS NULL, c.due, c.due IS NOT NULL AND c.urgent DESC, c.received DESC, c.id DESC LIMIT '
			. self::FIRST . ') AS first, ' . self::answerParts($today) . ' FROM (' . $messages->limit(self::MATERIALIZE)->assemble() . ") c GROUP BY c.mailboxid, c.own, c.openrank, c.kind, c.done, $callback, $fresh");
		$answers = $this->glance($parts);
		if ($wide) $parts = array_filter($parts, static fn(array $part) => (int)$part['mailboxid'] === $mailboxId);
		$ranks = $unread = $first = [];
		$rest = $tidy = $groups = $single = $total = $upto = $digest = $information = $done = 0;
		foreach ($parts as $part) {
			$rank = (int)$part['openrank'];
			$total += (int)$part['total'];
			$upto = max($upto, (int)$part['upto']);
			$digest ^= (int)$part['digest'];
			if (!(int)$part['own'] && $rank > 0) {
				$ranks[$rank] = ($ranks[$rank] ?? 0) + (int)$part['total'];
				if ((int)$part['unchecked'] > 0) $unread[(int)$part['mailboxid']] = ($unread[(int)$part['mailboxid']] ?? 0) + (int)$part['unchecked'];
				if ($rank <= 3) array_push($first, ...explode(',', (string)$part['first']));
			}
			if (!(int)$part['own'] && $rank === 0 && $part['kind'] !== null) {
				$tidy += (int)$part['total'];
				$groups += (int)$part['groups'];
				$single += (int)$part['single'];
			} else $rest += (int)$part['total'];
			// Neither open nor to tidy up: done, else pure information (each apart from the open tasks, tasks()).
			if (!(int)$part['own'] && $rank === 0 && $part['kind'] === null) (int)$part['done'] ? $done += (int)$part['total'] : $information += (int)$part['total'];
		}
		ksort($ranks);
		ksort($unread);
		// The rows shown, read by their IDs as the lists order them (rows()).
		$read = function (array $view, array $ids, bool $open, int $limit, bool $ranked = true) use ($mailboxId, $folder, $zone): array {
			if (!$ids) return [];
			$select = $this->scoped($mailboxId, $folder, $view, $zone, $ranked, $ids);
			return $this->rows($open ? $select->having('openrank BETWEEN 1 AND 3') : $select, $zone, $open, $view, $limit, 0);
		};
		$listFilter = self::rest($filter, $folder);
		// The newest messages of the place among which the latest ones of both parts are looked for.
		$newestLimit = 4 * ($this->pageSize + self::TIDY_FIRST);
		$tidyFilter = ['view' => 'tidy'] + $filter;
		// The latest of the rest and of those to tidy up are among the newest messages of the place, as a rule among the
		// first few hundred; when the newest belong mostly to the other part, the separate queries list them.
		$newest = array_map('intval', $this->db->fetchCol($this->scoped($mailboxId, $folder, ['rest' => false] + $filter, $zone)->columns('m.id')
			->order(['m.receivedutc DESC', 'm.id DESC'])->limit($newestLimit)));
		// The first matters stand above the list and on none of its pages (messages()).
		$firstRows = $this->placed($read($firstFilter = ['view' => 'open', 'first' => true] + $filter, $first, true, self::FIRST, false), $firstFilter);
		$above = array_map(static fn(array $row) => (int)$row['id'], $firstRows);
		$rows = $read($listFilter, array_values(array_diff($newest, $above)), false, $this->pageSize);
		$tidyRows = $read($tidyFilter, $newest, false, self::TIDY_FIRST);
		if (count($newest) === $newestLimit && count($rows) < min($this->pageSize, $rest - count($above))) $rows = $this->messages($mailboxId, 1, $listFilter, $zone, $folder, null, $above)['rows'];
		if (count($newest) === $newestLimit && count($tidyRows) < min(self::TIDY_FIRST, $tidy)) $tidyRows = $this->tidyFirst($mailboxId, $folder, $filter, $zone);
		$pages = max(1, (int)ceil(max(0, $rest - count($above)) / $this->pageSize));
		// Since the last review: the open ones of before and the newest ID over all, as triage() counts them.
		$since = $filter['since'] ? $this->triage($mailboxId, $folder, $filter, $zone) : null;
		return ['list' => ['rows' => $rows, 'total' => $rest, 'above' => count($above), 'page' => 1, 'pages' => $pages, 'next' => $pages > 1 ? $this->pageKey(end($rows) ?: null, false, $listFilter) : null, 'previous' => null],
			'first' => $firstRows, 'tidyFirst' => $tidyRows,
			'triage' => ['ranks' => $ranks, 'upto' => $since['upto'] ?? $upto, 'older' => $since['older'] ?? 0, 'reviewed' => $this->reviewed($mailboxId, $folder), 'unchecked' => $unread, 'information' => $information, 'done' => $done],
			'tidy' => ['groups' => [], 'count' => $groups, 'total' => $tidy, 'more' => $groups, 'single' => $single], 'state' => $this->stateOf($total, $digest, $zone), 'answers' => $answers];
	}

	// A limit no place reaches: it keeps the pass of start() a table of its own, so each column of a message (its rank
	// above all) is computed once, however often the parts and glance() read it, instead of once per use.
	private const MATERIALIZE = 1000000000;
	// The questions the start view answers at a glance (glance()), in their order.
	public const ANSWERS = ['today', 'important', 'deadline', 'reply', 'callback', 'internal', 'waiting', 'info', 'tidy', 'done'];
	// The most entries a question names.
	public const ANSWER_FIRST = 3;

	/**
	 * Per part of start() (c: one message each) the entries a question of glance() may name, each as a key that sorts as
	 * the list does and the ID: the open ones (ranks 1 to 5) in the order of the first matters, those with a deadline after
	 * today by that day, and the newest message of a part that is not open (information, to tidy up, done); and the
	 * earliest of those deadlines with their number. Own messages never. Only the open parts, which are small, sort more
	 * than one entry.
	 */
	private static function answerParts(string $today): string
	{
		$first = self::ANSWER_FIRST;
		$newest = "LPAD(COALESCE(UNIX_TIMESTAMP(c.received), 0), 11, '0')";
		$order = "CONCAT(COALESCE(c.openai, 0), COALESCE(c.openai AND c.past, 0), c.due IS NULL, COALESCE(c.due, '9999-12-31'), NOT COALESCE(c.due IS NOT NULL AND c.urgent, 0), LPAD(99999999999 - $newest, 11, '0'), LPAD(999999999999 - c.id, 12, '0'))";
		$later = "NOT c.own AND c.openrank BETWEEN 1 AND 5 AND c.due > $today";
		$top = "IF(c.openrank BETWEEN 1 AND 5 AND NOT c.own, CONCAT($order, '#', c.id), NULL)";
		$soon = "IF($later, CONCAT(c.due, $order, '#', c.id), NULL)";
		// To tidy up without a doubt: a message the server is not sure about is to check first (tidyDoubt()).
		return "GROUP_CONCAT($top ORDER BY $top LIMIT $first) AS top, MAX(IF(c.openrank = 0 AND NOT c.own AND NOT c.doubt, CONCAT($newest, LPAD(c.id, 12, '0'), '#', c.id), NULL)) AS latest,"
			. " GROUP_CONCAT($soon ORDER BY $soon LIMIT $first) AS soon, MIN(IF($later, c.due, NULL)) AS nextdue, SUM($later) AS later";
	}

	/**
	 * The ten questions of the start view (ANSWERS) from the parts of start() over every mailbox the user sees, each with
	 * its number and up to ANSWER_FIRST entries (ID, mailbox, sender, subject): due or overdue today (rank 1), urgent (2),
	 * the earliest later deadline of an open message (its day, how many have a later deadline), a written reply (3), a call
	 * back only (3, callback), other work (4, those checked by the AI or where it does not check; the ones it did not
	 * check yet are counted apart as unchecked), waiting (5), pure information, what can be tidied up without a doubt and
	 * what is done (the newest of each). Reads the names of the entries in one query.
	 * @return array{questions: array<string, array{count: int, entries: list<array>, day?: ?string}>, unchecked: int}
	 */
	private function glance(array $parts): array
	{
		$count = array_fill_keys(self::ANSWERS, 0);
		$keys = array_fill_keys(self::ANSWERS, []);
		$unchecked = 0;
		$day = null;
		$ranks = [];
		foreach ($parts as $part) {
			if ((int)$part['own']) continue;
			$rank = (int)$part['openrank'];
			$total = (int)$part['total'];
			if ($rank > 0) $ranks[$rank] = ($ranks[$rank] ?? 0) + $total;
			$question = match (true) {
				$rank === 1 => 'today', $rank === 2 => 'important', $rank === 3 => (int)$part['callback'] ? 'callback' : 'reply', $rank === 4 => 'internal', $rank === 5 => 'waiting',
				$rank === 0 && $part['kind'] !== null => 'tidy', $rank === 0 => (int)$part['done'] ? 'done' : 'info', default => null,
			};
			if ($question === null) continue;
			$count['deadline'] += (int)$part['later'];
			if ($part['nextdue'] !== null && ($day === null || $part['nextdue'] < $day)) $day = $part['nextdue'];
			foreach (array_filter(explode(',', (string)$part['soon'])) as $key) $keys['deadline'][] = $key;
			// Work the AI did not check yet is named apart only, never as one of the questions.
			if ($question === 'internal' && (int)$part['unchecked'] > 0) {
				$unchecked += $total;
				continue;
			}
			if ($question === 'tidy') $total -= (int)$part['single'];
			$count[$question] += $total;
			foreach (array_filter(explode(',', (string)($rank > 0 ? $part['top'] : $part['latest']))) as $key) $keys[$question][] = $key;
		}
		$chosen = [];
		foreach ($keys as $question => $list) {
			in_array($question, ['info', 'tidy', 'done'], true) ? rsort($list) : sort($list);
			$chosen[$question] = array_map(static fn(string $key) => (int)substr($key, strrpos($key, '#') + 1), array_slice($list, 0, in_array($question, ['info', 'tidy', 'done'], true) ? 1 : self::ANSWER_FIRST));
		}
		$ids = array_values(array_unique(array_merge(...array_values($chosen))));
		$names = $ids ? array_column($this->db->fetchAll('SELECT id, mailboxid, fromname, fromaddress, subject FROM mailmessage WHERE clientid = ? AND id IN (' . implode(',', $ids) . ')', [$this->clientId]), null, 'id') : [];
		$questions = [];
		foreach (self::ANSWERS as $question) $questions[$question] = ['count' => $count[$question], 'entries' => array_values(array_filter(array_map(static fn(int $id) => isset($names[$id])
			? ['id' => $id, 'mailboxid' => (int)$names[$id]['mailboxid'], 'name' => (string)($names[$id]['fromname'] ?: $names[$id]['fromaddress']), 'subject' => (string)$names[$id]['subject']] : null, $chosen[$question])))]
			+ ($question === 'deadline' ? ['day' => $day] : []);
		// The ways of the tabs the phone does not show beside the block: all open tasks (tasks()), responses and those to check.
		return ['questions' => $questions, 'unchecked' => $unchecked, 'open' => self::tasks($ranks), 'response' => $ranks[6] ?? 0, 'check' => $ranks[7] ?? 0];
	}

	/**
	 * Open matters among the messages $assigned names (Mail_Service_Links::matters()): the open view of the INBOX of the
	 * user's mailboxes narrowed to them, with its ranks and order, as the list shows them; the number and the first $limit.
	 * @param string $assigned SQL condition on m (built from fixed parts and IDs only)
	 * @return array{total: int, rows: array}
	 */
	public function assigned(string $assigned, DateTimeZone $zone, int $limit): array
	{
		$filter = ['view' => 'open'] + self::filter([]);
		$select = $this->scoped(null, null, $filter, $zone)->where($assigned);
		$total = (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		return ['total' => $total, 'rows' => $total ? $this->rows($select, $zone, true, $filter, $limit, 0) : []];
	}

	/**
	 * Open matters of several objects at once (Mail_Service_Links::mattersFor()): per key the number of the messages its
	 * condition names among the open view of assigned(), and the highest of their ranks (the first of OPEN_RANKS). One
	 * grouped read; a message assigned to several keys counts for each. Keys without open matters are left out.
	 * @param array<string, string> $assigned key => SQL condition on m (built from fixed parts and IDs only)
	 * @return array<string, array{total: int, rank: string}>
	 */
	public function assignedFor(array $assigned, DateTimeZone $zone): array
	{
		if (!$assigned) return [];
		$keys = array_keys($assigned);
		$select = $this->scoped(null, null, ['view' => 'open'] + self::filter([]), $zone)->where('(' . implode(' OR ', $assigned) . ')')
			->columns(['openrank' => new Zend_Db_Expr($this->rank($zone))]);
		$totals = [];
		foreach (array_values($assigned) as $n => $condition) {
			$select->columns(['k' . $n => new Zend_Db_Expr("IF($condition, 1, 0)")]);
			array_push($totals, "SUM(x.k$n) AS t$n", "MIN(IF(x.k$n = 1, x.openrank, NULL)) AS r$n");
		}
		$row = $this->db->fetchRow('SELECT ' . implode(', ', $totals) . ' FROM (' . $select->assemble() . ') x');
		$result = [];
		foreach ($keys as $n => $key) if ((int)$row['t' . $n] > 0) $result[$key] = ['total' => (int)$row['t' . $n], 'rank' => self::OPEN_RANKS[(int)$row['r' . $n]]];
		return $result;
	}

	// Rows of a list (messages(), first()); $zone set: with the rank, reason and order of the open view.
	private function rows(Zend_Db_Select $select, DateTimeZone $zone, bool $open, array $filter, int $limit, int $offset, ?array $anchor = null): array
	{
		// Why a message of the tidy view is suggested (tidyKind()), and why one of the rest of the start view is not.
		if (in_array($filter['view'] ?? '', ['tidy', 'single'], true)) $select->columns(['tidykind' => new Zend_Db_Expr($this->tidyKind()), 'tidybasis' => new Zend_Db_Expr($this->tidyBasis()),
			'tidydoubt' => new Zend_Db_Expr($this->tidyDoubt()), 'tidyunclear' => new Zend_Db_Expr($this->tidyUnclear())]);
		if (!empty($filter['rest'])) $select->columns(['tidyhold' => new Zend_Db_Expr($this->tidyHold())]);
		if ($open) $select->columns(['openrank' => new Zend_Db_Expr($this->rank($zone)), 'replied' => new Zend_Db_Expr($this->replied()), 'aistate' => 'ait.state',
			'aiexpected' => new Zend_Db_Expr($this->aiExpected()), 'aiexpired' => new Zend_Db_Expr($this->expired($zone)), 'need' => 'mf.need', 'waitingon' => 'mf.waitingon', 'duedate' => new Zend_Db_Expr($this->deadline($zone)),
			'deadlineset' => 'mf.deadlineset', 'followup' => new Zend_Db_Expr(self::followup()), 'teamfollowup' => 'mf.followup', 'privatefollowup' => 'mp.followup',
			// The revision of the matter, so a decision taken in the row is bound to what the row showed (Mail_Service_Follow).
			'followrevision' => new Zend_Db_Expr('COALESCE(mf.revision, 0)'),
			'answered' => new Zend_Db_Expr("IF(mf.need = 'waiting', " . $this->answered() . ', 0)'), 'knowncontact' => new Zend_Db_Expr($this->known()),
			'businesssign' => new Zend_Db_Expr($this->business()),
			'answerid' => new Zend_Db_Expr("IF(mf.need = 'waiting' AND m.messageid IS NOT NULL AND m.messageid <> '', " . $this->answer(true) . ', NULL)'),
			// The tidy group of an automatic notification or list, where the rest of its series is (tidy()).
			'seriesgroup' => new Zend_Db_Expr("IF(m.bulkkind IN ('auto', 'list') AND " . self::files() . " = 0 AND NOT " . $this->known() . ", CONCAT(m.mailboxid, '.', IF(m.bulkkind = 'auto', 'auto', 'news'), '.', " . $this->tidyKey() . '), NULL)'),
			'opendue' => new Zend_Db_Expr($this->due($zone)),
			'openpast' => new Zend_Db_Expr($this->passed($zone)),
			'openai' => new Zend_Db_Expr('NOT ' . $this->peopleDue($zone)),
			'opennone' => new Zend_Db_Expr('(' . self::followup() . ' IS NULL AND ' . $this->deadline($zone) . ' IS NULL)'), 'sortreceived' => 'm.receivedutc',
			'opensign' => new Zend_Db_Expr($this->outage()), 'openurgent' => new Zend_Db_Expr($this->urgent()), 'opensecurity' => new Zend_Db_Expr($this->security()),
			'inreplyto' => 'm.inreplyto', 'decided' => new Zend_Db_Expr($this->decided())]);
		// The page after (before) an anchor: the open view compares its computed order, other lists their stored columns.
		if (!$open) $select->columns(['sortreceived' => 'm.receivedutc']);
		if ($anchor !== null) $open ? $select->having($this->beyond($anchor, $filter, true)) : $select->where($this->beyond($anchor, $filter, false));
		$reversed = ($anchor[0] ?? '') === 'before';
		$select = $this->worker($select->columns(['m.id', 'm.mailboxid', 'm.fromname', 'm.fromaddress', 'm.recipients', 'm.subject', 'm.receivedutc', 'attachmentcount' => new Zend_Db_Expr(self::files()), 'm.parsestatus',
			'm.serverremoved', 'm.serverdeleted', 'm.deliveryreport', 'm.folder', 'm.uid', 'm.uidvalidity', 'm.workstate', 'm.workuserid', 'm.workrevision', 'm.mark', 'mailbox' => 'b.name', 'mailboxtype' => 'b.type', 'owneruserid' => 'b.owneruserid', 'canwork' => 'mu.canwork', 'aimode' => 'b.aimode',
			'aireleased' => $this->aiReleased(), 'seen' => new Zend_Db_Expr('COALESCE(r.seen, m.seenatimport)')]))
			// Messages without a state: the latest stored in DEWAWI first, so one retrieved late with an old server date is found.
			->order($this->ordered($open, $filter, $reversed))->limit($limit, $offset);
		$rows = $this->db->fetchAll($open ? $this->earlier($select, $zone, $filter, $reversed) : $this->stated($select, $zone, $filter, $reversed));
		foreach ($rows as &$row) {
			if (isset($row['earlier'])) $row['earlier'] = (int)$row['earlier'];
			unset($row['inreplyto']);
			$row['recipients'] = $row['recipients'] !== null ? (array)json_decode($row['recipients'], true) : [];
			// That the sender is a contact is named only to users who may see contacts.
			if (isset($row['knowncontact'])) $row['knowncontact'] = (int)$row['knowncontact'] ? ($this->links()->allowed('contact') ? 'contact' : 'hidden') : null;
			// A known contact is named by knowncontact; the company of one only to users who may see contacts.
			if (($row['businesssign'] ?? null) === 'contact' || ($row['businesssign'] ?? null) === 'company' && !$this->links()->allowed('contact')) $row['businesssign'] = null;
			if (isset($row['tidydoubt'])) $row['tidydoubt'] = $this->doubtFor($row['tidydoubt']);
			if (array_key_exists('tidyunclear', $row)) $row['tidyunclear'] = isset($row['tidydoubt']) ? self::unclearFields($row['tidyunclear']) : [];
		}
		return $rows;
	}

	// The page of an open list with the earlier message each row names (followed(): listed with it for its need of a reply
	// alone, one step) as 'earlier', its ID or NULL: per listed row one lookup of its parent by key (mailbox_messageid),
	// ranked by the same rank() with and without folding, so a message is hidden only where a later one names it.
	private function earlier(Zend_Db_Select $select, DateTimeZone $zone, array $filter, bool $reversed): string
	{
		$parent = $this->scoped(null, null, ['view' => 'open'] + self::filter([]), $zone, false)->columns(['m.id'])->where('m.mailboxid = pg.mailboxid AND m.messageid = pg.inreplyto')
			->where('(' . $this->rank($zone) . ') = 0 AND (' . $this->rank($zone, false) . ') IN (3, 6)')->limit(1);
		$order = [];
		foreach ($this->sortKey(true, $filter) as $alias => $kind) $order[] = (str_starts_with(self::SORT_COLUMNS[$alias], '(') ? self::SORT_COLUMNS[$alias] : "pg.$alias") . (str_starts_with($kind, '-') !== $reversed ? ' DESC' : ' ASC');
		// Only a row that replies to a message looks one up.
		return "SELECT pg.*, IF(pg.inreplyto <> '', (" . $parent->assemble() . '), NULL) AS earlier FROM (' . $select->assemble() . ') pg ORDER BY ' . implode(', ', $order);
	}

	/**
	 * The rows of a list without ranks with what the open view names of each (VM-194): its deadline, follow-ups, what people
	 * decided, whether it was answered and an AI period that ran out. Read in an outer query over the page already limited
	 * ($select), so only the rows shown are looked up, in their order (sortKey(), $reversed).
	 */
	private function stated(Zend_Db_Select $select, DateTimeZone $zone, array $filter, bool $reversed): string
	{
		$state = $this->viewJoins($this->db->select()->from(['pg' => $select], ['*'])
			->join(['m' => 'mailmessage'], 'm.clientid = ' . $this->clientId . ' AND m.id = pg.id', [])->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', []))
			// Whether it was answered is named only for a reply the AI read as asked for while people decided nothing else.
			->columns(['replied' => new Zend_Db_Expr('IF(' . $this->aiResult() . " AND ait.reply = 'ja' AND (mf.need IS NULL OR mf.need = 'reply'), " . $this->replied() . ", '')"), 'aiexpired' => new Zend_Db_Expr($this->expired($zone)), 'need' => 'mf.need', 'waitingon' => 'mf.waitingon',
				'duedate' => new Zend_Db_Expr($this->deadline($zone)), 'deadlineset' => 'mf.deadlineset', 'teamfollowup' => 'mf.followup', 'privatefollowup' => 'mp.followup',
				'answerid' => new Zend_Db_Expr("IF(mf.need = 'waiting' AND m.messageid IS NOT NULL AND m.messageid <> '', " . $this->answer(true) . ', NULL)')]);
		// In the INBOX list below the start view (rest(), which ranks already): open as it arrived in a shared mailbox and
		// nothing to do for the AI made it information (no rank, where no other reason keeps it open); the row says why.
		if (!empty($filter['rest'])) $state->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), [])->columns(['aiidle' => new Zend_Db_Expr("IF(b.type = 'shared' AND m.workstate = 'open' AND m.workby IS NULL AND " . $this->idle() . ', (' . $this->rank($zone) . ') = 0, 0)')]);
		foreach ($this->sortKey(false, $filter) as $alias => $kind) $state->order(new Zend_Db_Expr("pg.$alias" . (str_starts_with($kind, '-') !== $reversed ? ' DESC' : ' ASC')));
		return $state->assemble();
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
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', ['mailbox' => 'name', 'mailboxaddress' => 'address', 'mailboxtype' => 'type', 'owneruserid', 'aimode', 'aireleased' => $this->aiReleased()])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', ['canwork'])
			->joinLeft(['wb' => 'user'], 'wb.id = m.workby AND wb.clientid = m.clientid', ['workbyname' => 'name']))
			->joinLeft(['f' => 'mailfolder'], 'f.clientid = m.clientid AND f.mailboxid = m.mailboxid AND f.name = m.folder', ['folderid' => 'id', 'folderrole' => 'role', 'folderspecialuse' => 'specialuse', 'folderdelimiter' => 'pathdelimiter'])
			->joinLeft(['r' => 'mailmessageuser'], $this->db->quoteInto('r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?', $this->userId), ['seen' => new Zend_Db_Expr('COALESCE(r.seen, m.seenatimport)'), 'serverstate'])
			->where('m.id = ?', $id)->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where($this->visible()));
		if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$row['canwork'] = $row['mailboxtype'] === 'shared' && (int)$row['canwork'];
		foreach (['replyto', 'recipients', 'cc'] as $field) $row[$field] = $row[$field] !== null ? (array)json_decode($row[$field], true) : [];
		// Images the text embeds (logos, signature pictures) stay available but do not count as files.
		$row['attachments'] = $this->db->fetchAll('SELECT id, ordering, filename, contenttype, disposition, contentid, size, sha256 FROM mailattachment WHERE clientid = ? AND mailmessageid = ? ORDER BY ordering', [$this->clientId, $id]);
		foreach ($row['attachments'] as &$attachment) $attachment['embedded'] = Mail_Service_Import::embedded($attachment, $row['bodyhtml']);
		unset($attachment);
		$row['files'] = count(array_filter($row['attachments'], static fn(array $attachment) => !$attachment['embedded']));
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
			$queue = $this->db->fetchAll($this->db->select()->from(['m' => 'mailmessage'], ['id', 'mailboxid', 'messageid', 'inreplyto', 'threadreferences', 'fromname', 'fromaddress', 'subject', 'receivedutc', 'attachmentcount' => new Zend_Db_Expr(self::files())])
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

	/**
	 * How many other visible messages the conversation of each listed message holds (thread()), for the hint of its row: the
	 * conversations of a page are followed together, in at most THREAD_ROUNDS reads of Message-ID and In-Reply-To over the
	 * user's mailboxes, so a page costs a few queries, never one per row. Messages are joined where one refers to another
	 * (In-Reply-To, References); copies in several folders count like on the message page. Only messages with others, at
	 * most THREAD_LIMIT - 1 each. @param list<int> $ids messages the user may see (rows of a list) @return array<int, int>
	 */
	public function conversations(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		$mailboxes = $ids ? array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id'))) : [];
		if (!$mailboxes) return [];
		$select = fn() => $this->db->select()->from(['m' => 'mailmessage'], ['id', 'messageid', 'inreplyto', 'threadreferences'])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->where('m.clientid = ?', $this->clientId)->where('m.mailboxid IN (?)', $mailboxes)->where('b.deleted = 0')->where($this->visible());
		$found = [];
		foreach ($this->db->fetchAll($select()->where('m.id IN (?)', $ids)) as $row) $found[(int)$row['id']] = $row;
		$queue = $found;
		$cap = count($ids) * self::THREAD_LIMIT;
		for ($round = 0; $round < self::THREAD_ROUNDS && $queue && count($found) < $cap; $round++) {
			$references = $replies = [];
			foreach ($queue as $row) {
				foreach (self::references($row) as $reference) $references[$reference] = $reference;
				if ((string)$row['messageid'] !== '') $replies[$row['messageid']] = $row['messageid'];
			}
			$conditions = [];
			if ($references) $conditions[] = $this->db->quoteInto('m.messageid IN (?)', array_values($references));
			if ($replies) $conditions[] = $this->db->quoteInto('m.inreplyto IN (?)', array_values($replies));
			if (!$conditions) break;
			$queue = [];
			foreach ($this->db->fetchAll($select()->where('(' . implode(' OR ', $conditions) . ')')->where('m.id NOT IN (?)', array_keys($found))->limit($cap - count($found))) as $row)
				$queue[(int)$row['id']] = $found[(int)$row['id']] = $row;
		}
		$parent = array_combine(array_keys($found), array_keys($found));
		$root = function (int $id) use (&$parent, &$root): int { return $parent[$id] === $id ? $id : $parent[$id] = $root($parent[$id]); };
		$byMessageId = [];
		foreach ($found as $id => $row) if ((string)$row['messageid'] !== '') $byMessageId[$row['messageid']][] = $id;
		foreach ($found as $id => $row) foreach (self::references($row) as $reference) foreach ($byMessageId[$reference] ?? [] as $other) $parent[$root($id)] = $root($other);
		$sizes = [];
		foreach (array_keys($found) as $id) $sizes[$root($id)] = ($sizes[$root($id)] ?? 0) + 1;
		$counts = [];
		foreach ($ids as $id) if (isset($found[$id]) && $sizes[$root($id)] > 1) $counts[$id] = min($sizes[$root($id)], self::THREAD_LIMIT) - 1;
		return $counts;
	}

	// The Message-IDs message $row refers to: its In-Reply-To and References.
	private static function references(array $row): array
	{
		return array_values(array_filter(array_unique(array_merge([(string)$row['inreplyto']], explode(' ', (string)$row['threadreferences']))), static fn(string $id) => $id !== ''));
	}

	/**
	 * "Unterhaltung auf einen Blick" of a conversation (thread(), oldest first): what was asked first, what came since,
	 * what we answered, what is wanted now, whose turn it is and by when. It rests only on what is stored: the visible
	 * messages, their AI hints where hints are shown and released for their mailbox, the answers sent through DEWAWI or
	 * from the mailbox's own address and the matters people set (Mail_Service_Follow, never private reminders). Nothing is
	 * evaluated anew; every point names the message it rests on, and a newest message without a hint is said to be
	 * unchecked instead of being filled from an older one. An answer counts only for the messages it replies to (its
	 * In-Reply-To and References, the source of an answer sent through DEWAWI), never by time alone; copies of one message
	 * count once; earlier messages in another branch that nothing replies to and predecessors that are not visible are
	 * named. Null for a single message.
	 * @return ?array{asked: array, since: array[], latest: ?array, ours: array[], turn: string, waitingon: ?string, due: ?array, followup: ?array, checked: int, inbound: int, branches: array[], missing: int}
	 */
	public function overview(array $thread): ?array
	{
		if (count($thread) < 2) return null;
		$ids = implode(',', array_map('intval', array_column($thread, 'id')));
		$ai = Mail_Service_Ai::enabled($this->clientId) ? "(a.checked IS NOT NULL AND b.aimode <> 'off' AND " . $this->aiReleased() . ')' : '0';
		$rows = $this->db->fetchAssoc("SELECT m.id, m.receivedutc AS date, m.fromname, m.fromaddress, m.subject, m.messageid, m.inreplyto, m.threadreferences,"
			. " (m.fromaddress <=> b.address OR EXISTS (SELECT 1 FROM mailsend s WHERE s.clientid = m.clientid AND s.mailmessageid = m.id)) AS ours,"
			. " IF($ai, a.summary, NULL) AS summary, IF($ai, a.reply, NULL) AS reply, IF($ai, a.nextstep, NULL) AS nextstep, IF($ai, a.deadline, NULL) AS deadline,"
			. " IF(f.deadlineset <=> 1, f.deadline, IF($ai, a.duedate, NULL)) AS due, f.deadlineset, f.need, f.waitingon, f.followup, m.workstate, m.mark"
			. " FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid LEFT JOIN mailai a ON a.clientid = m.clientid AND a.mailmessageid = m.id"
			. " LEFT JOIN mailfollow f ON f.clientid = m.clientid AND f.mailmessageid = m.id AND f.userid = 0 WHERE m.clientid = ? AND m.id IN ($ids)", [$this->clientId]);
		// Answers sent through DEWAWI whose copy is not among the visible messages.
		$sent = $this->db->fetchAll("SELECT s.sourceid, s.finished AS date, u.name FROM mailsend s LEFT JOIN user u ON u.id = s.userid AND u.clientid = s.clientid"
			. " WHERE s.clientid = ? AND s.sourceid IN ($ids) AND s.kind IN ('reply', 'replyall') AND s.state IN ('accepted', 'partial') AND (s.mailmessageid IS NULL OR s.mailmessageid NOT IN ($ids))", [$this->clientId]);
		// Copies of one message (the same Message-ID in several folders) count once: the copy with a hint, else the first.
		$events = $byId = [];
		foreach ($thread as $message) {
			$row = $rows[(int)$message['id']] ?? null;
			if ($row === null) continue;
			$key = (string)$row['messageid'] !== '' ? 'm:' . $row['messageid'] : 'i:' . (int)$message['id'];
			if (isset($events[$key])) { if ($events[$key]['summary'] === null && $row['summary'] !== null) $events[$key] = ['id' => (int)$message['id']] + $row; continue; }
			$events[$key] = ['id' => (int)$message['id']] + $row;
		}
		$events = array_values($events);
		foreach ($events as $event) if ((string)$event['messageid'] !== '') $byId[$event['messageid']] = $event;
		// What a message replies to, directly or through the messages it replies to (In-Reply-To, References).
		$ancestors = function (?array $event, array $seen = []) use (&$ancestors, $byId): array {
			if ($event === null) return [];
			$refs = array_filter(array_merge([(string)$event['inreplyto']], explode(' ', (string)$event['threadreferences'])), 'strlen');
			$all = array_fill_keys($refs, true);
			$parent = (string)$event['inreplyto'];
			if ($parent !== '' && isset($byId[$parent]) && !isset($seen[$parent]) && count($seen) < self::THREAD_LIMIT) $all += $ancestors($byId[$parent], $seen + [$parent => true]);
			return $all;
		};
		foreach ($events as $index => $event) $events[$index]['refs'] = $ancestors($event);
		// Answers sent through DEWAWI whose copy is not among the visible messages answer their source and what it replies to.
		foreach ($sent as $row) {
			$source = array_values(array_filter($events, fn(array $event) => $event['id'] === (int)$row['sourceid']))[0] ?? null;
			$refs = $source ? $source['refs'] + ((string)$source['messageid'] !== '' ? [$source['messageid'] => true] : []) : [];
			$events[] = ['id' => null, 'date' => $row['date'], 'fromname' => $row['name'], 'ours' => 1, 'source' => (int)$row['sourceid'], 'refs' => $refs];
		}
		usort($events, fn(array $a, array $b) => [$a['date'], (int)$a['id']] <=> [$b['date'], (int)$b['id']]);
		// Each message of the other side with the first answer of ours that replies to it (or to a later message of the
		// same branch); an answer in another branch answers nothing here. replied: anything at all refers to it.
		foreach ($events as $index => $event) {
			if ((int)$event['ours']) continue;
			$events[$index]['answered'] = null;
			$events[$index]['replied'] = false;
			foreach ($events as $other) {
				$refers = (string)$event['messageid'] !== '' && isset($other['refs'][$event['messageid']]) || ($other['source'] ?? null) === $event['id'];
				if (!$refers) continue;
				$events[$index]['replied'] = true;
				if ((int)$other['ours'] && $events[$index]['answered'] === null) $events[$index]['answered'] = $other['date'];
			}
		}
		// The direct predecessors named by In-Reply-To that are not visible: missing parts of the conversation.
		$missing = count(array_unique(array_filter(array_map(fn(array $event) => (string)($event['inreplyto'] ?? ''), $events), fn(string $parent) => $parent !== '' && !isset($byId[$parent]))));
		$inbound = array_values(array_filter($events, fn(array $event) => !(int)$event['ours']));
		$ours = array_values(array_filter($events, fn(array $event) => (int)$event['ours']));
		if (!$inbound) return null;
		$latest = end($inbound);
		// Whose turn: the other side when an answer of ours replies to the newest message, else as people decided, else as
		// the newest hint says.
		$turn = match (true) {
			$latest['answered'] !== null => 'them',
			$latest['workstate'] === 'done' || $latest['mark'] === 'done' => 'done',
			$latest['need'] === 'waiting' => 'waiting',
			in_array($latest['need'], ['reply', 'internal'], true) => 'us',
			$latest['reply'] === 'nein' => 'none',
			default => 'us',
		};
		// By when: the deadline of the newest message that names one, and the earliest follow-up of the team.
		$due = null;
		foreach (array_reverse($inbound) as $event) if ($event['due'] !== null || (!(int)$event['deadlineset'] && (string)$event['deadline'] !== '')) { $due = $event; break; }
		$followups = array_filter($inbound, fn(array $event) => $event['followup'] !== null);
		usort($followups, fn(array $a, array $b) => $a['followup'] <=> $b['followup']);
		return ['asked' => $inbound[0], 'since' => array_slice($inbound, 1, -1), 'latest' => count($inbound) > 1 ? $latest : null, 'ours' => $ours, 'turn' => $turn,
			'waitingon' => $turn === 'waiting' ? $latest['waitingon'] : null, 'due' => $due, 'followup' => $followups[0] ?? null,
			'checked' => count(array_filter($inbound, fn(array $event) => $event['summary'] !== null)), 'inbound' => count($inbound),
			// Earlier messages of the other side in another branch that nothing replies to, and parts not visible.
			'branches' => array_values(array_filter(array_slice($inbound, 0, -1), fn(array $event) => !$event['replied'] && $event['answered'] === null)), 'missing' => $missing];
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
		[$state, $user, $where] = $this->workChange($action, $target);
		$this->workStore($id, $action, $revision, $where, [$state, $user, $this->userId, gmdate('Y-m-d H:i:s')], $action === 'assign' ? (string)$target : null);
	}

	/**
	 * Takes back the user's own taking up from a row of the list ("Rückgängig"): the processing state of the message before it, from
	 * the session of that user, bound to the revision the taking up left and to the rights and condition of releasing it
	 * (work(): in progress by this user); logged as released. @throws RuntimeException 403, 409 (changed meanwhile)
	 */
	public function workBack(int $id, int $revision, array $before): void
	{
		[, , $where] = $this->workChange('release', null);
		$this->workStore($id, 'release', $revision, $where, [$before['workstate'], $before['workuserid'], $before['workby'], $before['workchanged']], null);
	}

	// Sets the processing state of request $id ($values: state, responsible, actor, time) where $where allows it at $revision,
	// with its entry in the history of the matter; 403 or 409 when it did not.
	private function workStore(int $id, string $action, int $revision, string $where, array $values, ?string $log): void
	{
		$this->db->beginTransaction();
		try {
			$changed = $this->db->query('UPDATE mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid'
				. ' SET m.workstate = ?, m.workuserid = ?, m.workby = ?, m.workchanged = ?, m.workrevision = m.workrevision + 1 WHERE ' . $where,
				[...$values, $this->clientId, $id, $revision])->rowCount();
			// Taking over, finishing, reopening, releasing and handing over stay traceable in the history of the matter.
			if ($changed === 1) $this->logChange($id, $action, $log);
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
		if ($changed === 1) return;
		$message = $this->message($id);
		if (!$message['canwork']) throw new RuntimeException('MAIL_DENIED', 403);
		throw new RuntimeException('MAIL_WORK_CONFLICT', 409);
	}

	// The new processing state and responsible employee of a work action, with the condition under which the user may take it.
	private function workChange(string $action, ?int $target): array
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
		return [$state, $user, "m.clientid = ? AND m.id = ? AND m.workrevision = ? AND b.deleted = 0 AND b.type = 'shared' AND " . $this->editor($me) . ' AND ' . $this->visible() . ' AND ' . $allowed];
	}

	/**
	 * Finishing a message after a reply from the list (Mail_IndexController::replyAction()): in a personal mailbox its
	 * owner marks it done (flag()), in a shared one an editor finishes it bound to the processing revision the list showed
	 * (work()). finishable() is the same test without a change, before the reply is sent.
	 */
	public function finish(array $message, int $revision): void
	{
		if ($message['mailboxtype'] === 'personal') $this->flag((int)$message['id'], 'done');
		else $this->work((int)$message['id'], 'done', $revision);
	}

	public function finishable(array $message, int $revision): bool
	{
		if ($message['mailboxtype'] === 'personal') return (bool)$this->db->fetchOne("SELECT 1 FROM mailbox WHERE clientid = ? AND id = ? AND owneruserid = ? AND type = 'personal'", [$this->clientId, (int)$message['mailboxid'], $this->userId]);
		[, , $where] = $this->workChange('done', null);
		return (bool)$this->db->fetchOne('SELECT 1 FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid WHERE ' . $where, [$this->clientId, (int)$message['id'], $revision]);
	}

	// One entry of the history of a message's matter (mailfollowlog), shared with the members of its mailbox.
	private function logChange(int $id, string $action, ?string $value): void
	{
		$this->db->query('INSERT INTO mailfollowlog (clientid, mailboxid, mailmessageid, userid, actor, action, value, created) SELECT clientid, mailboxid, id, 0, ?, ?, ?, ? FROM mailmessage WHERE clientid = ? AND id = ?',
			[$this->userId, $action, $value, gmdate('Y-m-d H:i:s'), $this->clientId, $id]);
	}

	/** Active members with the edit permission of the message's mailbox, for handing a request over; only for its editors. */
	public function editors(array $message): array
	{
		if (!$message['canwork']) return [];
		return $this->db->fetchAll('SELECT u.id, u.name FROM mailboxuser e JOIN user u ON u.id = e.userid AND u.clientid = e.clientid AND u.activated = 1 AND u.deleted = 0'
			. ' WHERE e.clientid = ? AND e.mailboxid = ? AND e.canwork = 1 ORDER BY u.name, u.id', [$this->clientId, (int)$message['mailboxid']]);
	}

	/**
	 * People a request of the list's shared mailboxes (one, or all this user is a member of) can be with, for the worker
	 * filter: active members with the edit permission there; none for a personal mailbox.
	 * @return list<array{id: string, name: string}>
	 */
	public function workers(?int $mailboxId): array
	{
		return $this->db->fetchAll('SELECT DISTINCT u.id, u.name FROM mailboxuser me JOIN mailbox b ON b.id = me.mailboxid AND b.clientid = me.clientid AND b.deleted = 0 AND b.type = \'shared\''
			. ' JOIN mailboxuser e ON e.clientid = me.clientid AND e.mailboxid = me.mailboxid AND e.canwork = 1 JOIN user u ON u.id = e.userid AND u.clientid = e.clientid AND u.activated = 1 AND u.deleted = 0'
			. ' WHERE me.clientid = ? AND me.userid = ?' . ($mailboxId !== null ? ' AND me.mailboxid = ' . (int)$mailboxId : '') . ' ORDER BY u.name, u.id', [$this->clientId, $this->userId]);
	}

	/** Whether a member mailbox shows AI hints, so the list offers their filters. */
	public function aiShown(array $mailboxes): bool
	{
		foreach ($mailboxes as $mailbox) if (Mail_Service_Ai::mode($this->clientId, $mailbox) !== 'off') return true;
		return false;
	}

	/** AI hints of listed messages by id: results of mailboxes whose hints are shown to this user (also while a repeat of one is open). */
	public function hints(array $rows): array
	{
		$ids = $this->hinted($rows);
		if (!$ids) return [];
		$hints = $this->db->fetchAssoc("SELECT mailmessageid, category, priority, reply, replykind, summary, nextstep, deadline, duedate, omitted FROM mailai WHERE clientid = ? AND mailmessageid IN (" . implode(',', $ids) . ') AND checked IS NOT NULL', [$this->clientId]);
		// A summary or next step that looks like credentials is not listed (as a preview, previews()).
		foreach ($hints as &$hint) foreach (['summary', 'nextstep'] as $field) if ($hint[$field] !== null && Mail_Service_Ai::secret($hint[$field])) $hint[$field] = null;
		return $hints;
	}

	/**
	 * Open, failed or manual AI checks of listed messages whose hints are shown, by id: pending (queued or waiting), running,
	 * failed (sent, answer unusable or refused) or manual (never sent: only an attachment, no text, credentials), with the
	 * reason of a manual one (Mail_Service_Ai::input()) for the list. @return array<int, array{state: string, reason: ?string}>
	 */
	public function checks(array $rows): array
	{
		$ids = $this->hinted($rows);
		if (!$ids) return [];
		$rows = $this->db->fetchAll("SELECT mailmessageid, state, error FROM mailai WHERE clientid = ? AND mailmessageid IN (" . implode(',', $ids) . ") AND state IN ('queued', 'waiting', 'running', 'failed', 'manual')", [$this->clientId]);
		$checks = [];
		foreach ($rows as $row) $checks[(int)$row['mailmessageid']] = ['state' => in_array($row['state'], ['queued', 'waiting'], true) ? 'pending' : $row['state'],
			'reason' => $row['state'] === 'manual' && in_array($row['error'], self::MANUAL_REASONS, true) ? $row['error'] : null];
		return $checks;
	}

	/** Replies prepared for this user without a request, of listed messages whose hints are shown (Mail_Service_Suggest::prepared()). */
	public function prepared(array $rows): array
	{
		return Mail_Service_Suggest::prepared($this->db, $this->clientId, $this->userId, $this->hinted($rows));
	}

	/** Ids of listed messages whose AI hints are shown to this user. @return list<int> */
	private function hinted(array $rows): array
	{
		return array_map('intval', array_column(array_filter($rows, fn(array $row) => Mail_Service_Ai::mode($this->clientId, ['type' => $row['mailboxtype']] + $row) !== 'off'), 'id'));
	}

	/**
	 * AI hint of a message for this user, null when hints are not shown for it: the work item with its result (checked: its
	 * time, null without one; kept while a repeated check is open or failed), whether this user may request a check
	 * (editors of a shared, the owner of a personal mailbox, messages of the INBOX; in a personal mailbox only the INBOX on
	 * the mail server), whether only the edit permission is missing for that, and why waiting work is delayed (paused,
	 * limit). Reading it never requests a check.
	 * @return array{job: ?array, canrequest: bool, reader: bool, delay: ?string}|null
	 */
	public function hint(array $message): ?array
	{
		if (Mail_Service_Ai::mode($this->clientId, ['type' => $message['mailboxtype']] + $message) === 'off') return null;
		$job = $this->db->fetchRow('SELECT state, origin, generation, error, category, priority, reply, replykind, summary, nextstep, deadline, omitted, truncated, requested, finished, checked FROM mailai WHERE clientid = ? AND mailmessageid = ?',
			[$this->clientId, (int)$message['id']]) ?: null;
		$inbox = $message['folder'] === Mail_Service_Folders::INBOX || $message['folder'] === null && $message['mailboxtype'] === 'shared';
		if (!$job && !$inbox) return null;
		$state = $job['state'] ?? null;
		$editor = $message['mailboxtype'] === 'personal' || $message['canwork'];
		return ['job' => $job, 'canrequest' => $inbox && $editor, 'reader' => $inbox && !$editor,
			'delay' => in_array($state, ['waiting', 'queued'], true) ? Mail_Service_AiWorker::delay($this->db, $this->clientId, in_array($job['origin'], Mail_Service_Ai::SHARED, true)) : null];
	}

	/**
	 * State of the AI check of a message as a page shows it (generation and state of its work item, 0 without one): a
	 * request made from that page is bound to it (analyse()).
	 */
	public static function seen(?array $job): string { return $job ? (int)$job['generation'] . '-' . $job['state'] : '0'; }

	/**
	 * Requests the AI hint of a message of the INBOX (editors of a shared, the owner of a personal mailbox whose hints are
	 * shown). A waiting or running check stays as it is, so a repeated request costs nothing. A message queued (a check of
	 * existing or of several ticked messages) or waiting for a retry within their share is checked next, as a requested
	 * check. A request from a page ($seen: the state it showed, seen()) is taken only while the check is still in exactly
	 * that state: a double click, an old form after a result, a failure or a stop, and a second editor who saw the same
	 * state request nothing more. From the state shown, a failed check is tried again and a result is checked again: it
	 * stays shown until the new one replaces it. Without $seen (calls of the application itself) a failed check is
	 * repeated only with $retry and a result never. $select queues the request within the share of the daily limit
	 * (Mail_Service_Ai::SHARED, one of several ticked messages) instead of before it; a check already planned stays as it is.
	 * Decided under a shared lock of the mailbox and a lock of the message, so a change of its mode or release at the same
	 * time either comes first and is seen, or waits and then drops this request (an old page never revives a revoked release).
	 * @return string requested, repeated (a result checked again), pending (already planned, waiting or running), done
	 *         (a result, or to be checked by a person), failed (without $seen: repeat with $retry) or stale (the page showed
	 *         another state)
	 * @throws RuntimeException 404 (not visible, hints not shown, other folder), 403 (no edit permission)
	 */
	public function analyse(int $id, bool $retry, ?string $seen = null, bool $select = false): string
	{
		$mailboxId = (int)$this->message($id)['mailboxid'];
		$this->db->beginTransaction();
		try {
			$this->db->fetchOne('SELECT id FROM mailbox WHERE clientid = ? AND id = ? LOCK IN SHARE MODE', [$this->clientId, $mailboxId]);
			$message = $this->message($id);
			$hint = $this->hint($message);
			if (!$hint || (int)$message['mailboxid'] !== $mailboxId) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if (!$hint['canrequest']) throw new RuntimeException($hint['reader'] ? 'MAIL_DENIED' : 'MAIL_NOT_FOUND', $hint['reader'] ? 403 : 404);
			// The message row serializes requests for it, also while it has no work item yet.
			$this->db->fetchOne('SELECT id FROM mailmessage WHERE clientid = ? AND id = ? FOR UPDATE', [$this->clientId, $id]);
			$job = $this->db->fetchRow('SELECT id, state, origin, generation, checked FROM mailai WHERE clientid = ? AND mailmessageid = ? FOR UPDATE', [$this->clientId, $id]) ?: null;
			$state = $job['state'] ?? null;
			$planned = $state === 'queued' || $state === 'waiting' && in_array($job['origin'], Mail_Service_Ai::SHARED, true);
			$outcome = match (true) {
				$seen !== null && $seen !== self::seen($job) => in_array($state, ['queued', 'waiting', 'running'], true) ? 'pending' : 'stale',
				in_array($state, ['queued', 'waiting', 'running'], true) && ($select || !$planned) => 'pending',
				$job === null, $planned, $state === 'discarded' && $job['checked'] === null => 'requested',
				$state === 'failed' && $job['checked'] === null => $retry || $seen !== null ? 'requested' : 'failed',
				$state === 'manual' && $job['checked'] === null, $seen === null => 'done',
				default => 'repeated' };
			if (in_array($outcome, ['requested', 'repeated'], true)) {
				[$origin, $queue] = $select ? ['select', 'queued'] : ['manual', 'waiting'];
				$now = gmdate('Y-m-d H:i:s');
				// A new generation: a late result of an earlier attempt is never taken over. A repeat leaves the result; a message
				// its check of existing messages had finished keeps that outcome for the progress (bulkstate, set before state).
				if ($job === null) $this->db->query('INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, state, created, requested) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
					[$this->clientId, $mailboxId, $id, $message['rawsha256'], $origin, $this->userId, $queue, $now, $now]);
				else $this->db->query("UPDATE mailai SET bulkstate = IF(bulkid IS NOT NULL AND bulkstate IS NULL AND state IN ('done', 'failed', 'manual', 'discarded'), state, bulkstate),"
					. ' state = ?, origin = ?, requestedby = ?, rawsha256 = ?, generation = generation + 1, attempts = 0,'
					. ' nextattempt = NULL, error = NULL, detail = NULL, requested = ?, started = NULL, finished = NULL WHERE id = ? AND state = ? AND generation = ?',
					[$queue, $origin, $this->userId, $message['rawsha256'], $now, (int)$job['id'], $state, (int)$job['generation']]);
			}
			$this->db->commit();
			return $outcome;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	/**
	 * Mit KI prüfen for messages ticked in the list that it offered to check, with the state it showed for each ($seen:
	 * message id => seen(), at most PICKABLE): each as analyse() decides for this user from that state, so a failed check
	 * is tried again and a result checked again only as shown. Several messages are queued within the share of the daily
	 * limit, so a selection never takes the room of new arrivals; one message is requested as on its page. Read state,
	 * folder and processing stay as they are.
	 * @return array{new: int, repeat: int, pending: int, skipped: int} skipped: changed since shown, manual or no longer allowed
	 * @throws DomainException MAIL_AI_SELECT_NONE when none is ticked, MAIL_AI_SELECT_SHARE when the daily limit leaves no
	 *         share for several messages
	 * @throws RuntimeException 404 or 403 when this user may check none of them
	 */
	public function check(array $seen): array
	{
		if (!$seen) throw new DomainException('MAIL_AI_SELECT_NONE');
		$select = count($seen) > 1;
		if ($select && Mail_Service_Ai::bulkDaily(Mail_Service_Ai::access($this->db, $this->clientId)['daily']) === 0) throw new DomainException('MAIL_AI_SELECT_SHARE');
		$counts = ['new' => 0, 'repeat' => 0, 'pending' => 0, 'skipped' => 0];
		$denied = [];
		foreach ($seen as $id => $shown) {
			try {
				$state = $this->analyse((int)$id, true, (string)$shown, $select);
			} catch (RuntimeException $exception) {
				if (!in_array($exception->getCode(), [403, 404], true)) throw $exception;
				$denied[] = $exception;
				$state = 'denied';
			}
			$counts[['requested' => 'new', 'repeated' => 'repeat', 'pending' => 'pending'][$state] ?? 'skipped']++;
		}
		if (count($denied) === count($seen)) {
			foreach ($denied as $exception) if ($exception->getCode() === 403) throw $exception;
			throw $denied[0];
		}
		return $counts;
	}

	/**
	 * What Mit KI prüfen would do for each listed message this user may check (editors of a shared, the owner of a personal
	 * mailbox whose hints are shown, messages of the INBOX): new (no result yet, also after a failure), repeat (a result
	 * that would be checked again), pending (planned, waiting or running) or none (to be checked by a person), with the
	 * state shown (seen()) a request is bound to.
	 * @return array<int, array{kind: string, seen: string}> message id => kind and state
	 */
	public function checkable(array $rows): array
	{
		$rows = array_filter($rows, fn(array $row) => ($row['folder'] === Mail_Service_Folders::INBOX || $row['folder'] === null && $row['mailboxtype'] === 'shared')
			&& ($row['mailboxtype'] === 'personal' ? (int)$row['owneruserid'] === $this->userId : (int)$row['canwork']) && Mail_Service_Ai::mode($this->clientId, ['type' => $row['mailboxtype']] + $row) !== 'off');
		if (!$rows) return [];
		$jobs = $this->db->fetchAssoc('SELECT mailmessageid, state, generation, checked FROM mailai WHERE clientid = ? AND mailmessageid IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')', [$this->clientId]);
		$kinds = [];
		foreach ($rows as $row) {
			$job = $jobs[(int)$row['id']] ?? null;
			$kinds[(int)$row['id']] = ['kind' => match (true) {
				$job !== null && in_array($job['state'], ['queued', 'waiting', 'running'], true) => 'pending',
				$job !== null && $job['checked'] !== null => 'repeat',
				$job !== null && $job['state'] === 'manual' => 'none',
				default => 'new' }, 'seen' => self::seen($job)];
		}
		return $kinds;
	}

	/**
	 * Why Mit KI prüfen is not offered for listed messages of the INBOX that checkable() leaves out, for a tenant with AI
	 * access: reader (a mailbox this user may only read) or off (hints switched off or not released for the mailbox). Only
	 * a note for the list: each request is decided anew (analyse()).
	 * @return array<int, string> message id => reader or off
	 */
	public function uncheckable(array $rows): array
	{
		if (!Mail_Service_Ai::enabled($this->clientId)) return [];
		$reasons = [];
		foreach ($rows as $row) if ($row['folder'] === Mail_Service_Folders::INBOX || $row['folder'] === null && $row['mailboxtype'] === 'shared') {
			if (Mail_Service_Ai::mode($this->clientId, ['type' => $row['mailboxtype']] + $row) === 'off') $reasons[(int)$row['id']] = 'off';
			elseif (!($row['mailboxtype'] === 'personal' ? (int)$row['owneruserid'] === $this->userId : (int)$row['canwork'])) $reasons[(int)$row['id']] = 'reader';
		}
		return $reasons;
	}

	/**
	 * Mailboxes of a check of existing messages: the single INBOX of the list (the mailbox or its INBOX folder) or, for the
	 * list of all inboxes, every mailbox of this user, each a shared or an own personal mailbox whose hints are shown, with
	 * canwork: whether this user may start and stop such checks there (editors of a shared mailbox, the owner of a personal
	 * one). Empty for every other place (other folders, hints off). @return array<int, array> mailbox id => mailbox
	 * @throws RuntimeException 404 when the user is no member of the mailbox named
	 */
	private function bulkMailboxes(?int $mailboxId, ?array $folder): array
	{
		if ($folder !== null) {
			if ($folder['folder'] !== Mail_Service_Folders::INBOX) return [];
			$mailboxId = (int)$folder['id'];
		}
		$select = $this->mailboxSelect()->columns(['type', 'aimode', 'aireleased' => $this->aiReleased(), 'canwork' => 'mu.canwork'])->order('b.id');
		if ($mailboxId !== null) $select->where('b.id = ?', $mailboxId);
		$rows = $this->db->fetchAll($select);
		if ($mailboxId !== null && !$rows) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$mailboxes = [];
		foreach ($rows as $row) if (Mail_Service_Ai::mode($this->clientId, $row) !== 'off') $mailboxes[(int)$row['id']] = ['canwork' => $row['type'] === 'personal' ? 1 : (int)$row['canwork']] + $row;
		return $mailboxes;
	}

	/**
	 * What a check of existing messages takes from the list by its AI filter: unchecked (never checked or dropped, also
	 * without that filter), failed (checked again, except those the service refused for the message itself: BULK_KEPT,
	 * requested again one by one on its page) or checked (results checked again; each stays shown until a new one replaces
	 * it). null for pending checks.
	 */
	public static function bulkKind(array $filter): ?string
	{
		return ['' => 'unchecked', 'unchecked' => 'unchecked', 'failed' => 'failed', 'checked' => 'checked'][$filter['aistate'] ?? ''] ?? null;
	}

	// Messages of the list (place and filter, over all pages) such a check covers in these mailboxes: those of its kind
	// (bulkKind()), on the server (in a personal mailbox only in its INBOX on the mail server).
	private function bulkScope(array $mailboxes, array $filter, DateTimeZone $zone, bool $kept = false): ?Zend_Db_Select
	{
		$filter += self::filter([]);
		$kind = self::bulkKind($filter);
		if ($kind === null || !$mailboxes) return null;
		// One mailbox keeps the query of its own list (m.mailboxid = ?), so its plan stays the same.
		$single = count($mailboxes) === 1 ? (int)array_key_first($mailboxes) : null;
		$select = $this->scoped($single, null, ['aistate' => $kind] + $filter, $zone)->where('m.serverremoved IS NULL AND m.serverdeleted IS NULL')->where("b.type = 'shared' OR m.folder = ?", Mail_Service_Folders::INBOX);
		if ($single === null) $select->where('m.mailboxid IN (?)', array_keys($mailboxes));
		if ($kind === 'failed') $select->where($kept ? 'ais.error IN (?)' : "COALESCE(ais.error, '') NOT IN (?)", self::BULK_KEPT);
		return $select;
	}

	/**
	 * Selection of a check of existing messages up to the newest id $upto (null: the newest now; later arrivals are never
	 * part of it): the number of messages, the BULK_MAX newest of them by date of receipt as the list shows them (ties: the
	 * latest stored), and the digest of this selection ($place: the mailbox, or the list of all inboxes) a start must match,
	 * so a start queues exactly the selection shown.
	 * @return array{count: int, upto: int, ids: int[], digest: string}
	 */
	private function bulkSelection(int|string $place, Zend_Db_Select $select, array $filter, DateTimeZone $zone, ?int $upto): array
	{
		$upto ??= (int)$this->db->fetchOne((clone $select)->columns(['upto' => new Zend_Db_Expr('MAX(m.id)')]));
		$select->where('m.id <= ?', $upto);
		$count = (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		$ids = $count ? array_map('intval', $this->db->fetchCol($select->columns(['m.id'])->order(['m.receivedutc DESC', 'm.id DESC'])->limit(Mail_Service_Ai::BULK_MAX))) : [];
		$filter += self::filter([]);
		ksort($filter);
		$digest = hash('sha256', json_encode([$this->clientId, $this->userId, $place, $filter, $zone->getName(), $upto, $count, $ids], JSON_THROW_ON_ERROR));
		return ['count' => $count, 'upto' => $upto, 'ids' => $ids, 'digest' => $digest];
	}

	/**
	 * Check of existing messages (E4.1b) of the list, for its members: for editors the messages it would cover over all
	 * pages in the mailboxes they may edit (count, the newest BULK_MAX it takes and the digest of this selection a start
	 * must match), its kind (bulkKind()), what it leaves out (readonly: messages of the same selection in mailboxes this user
	 * may only read, kept: failures refused for the message itself), the room left today for such checks (share: none with
	 * a daily limit of 1) and the progress of the checks of these mailboxes. mailbox: null for the list of all inboxes. null
	 * where no such check is offered.
	 * @return array{mailbox: ?int, kind: ?string, canwork: bool, count: int, upto: int, take: int, digest: ?string, readonly: int, kept: int, room: int, share: int, progress: ?array}|null
	 */
	public function bulkOffer(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): ?array
	{
		$mailboxes = $this->bulkMailboxes($mailboxId, $folder);
		if (!$mailboxes) return null;
		$editable = array_filter($mailboxes, static fn(array $mailbox) => (bool)$mailbox['canwork']);
		$place = $mailboxId === null && $folder === null ? 'all' : array_key_first($mailboxes);
		$kind = self::bulkKind($filter + self::filter([]));
		$select = $this->bulkScope($editable, $filter, $zone);
		$selection = $select ? $this->bulkSelection($place, $select, $filter, $zone, null) : ['count' => 0, 'upto' => 0, 'ids' => [], 'digest' => null];
		$count = fn(?Zend_Db_Select $select) => $select ? (int)$this->db->fetchOne($select->columns(['total' => new Zend_Db_Expr('COUNT(*)')])) : 0;
		$share = Mail_Service_Ai::bulkDaily(Mail_Service_Ai::access($this->db, $this->clientId)['daily']);
		$calls = (int)$this->db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ?', [$this->clientId, gmdate('Y-m-d')]);
		return ['mailbox' => $place === 'all' ? null : $place, 'kind' => $kind, 'canwork' => (bool)$editable, 'count' => $selection['count'], 'upto' => $selection['upto'], 'take' => count($selection['ids']),
			'digest' => $selection['digest'], 'readonly' => $place === 'all' ? $count($this->bulkScope(array_diff_key($mailboxes, $editable), $filter, $zone)) : 0,
			'kept' => $kind === 'failed' ? $count($this->bulkScope($editable, $filter, $zone, true)) : 0,
			'room' => max(0, $share - $calls), 'share' => $share, 'progress' => $this->bulkProgress(array_keys($mailboxes))];
	}

	/**
	 * Starts a check of existing messages of the list exactly as it was shown: under the locks of the mailboxes concerned
	 * (in a fixed order) the rights and the selection up to the newest id shown ($upto) are checked again; only when its
	 * digest still matches the one shown are these messages, at most BULK_MAX, queued as work items of a new check per
	 * mailbox. Only in mailboxes this user may edit (editors of a shared, the owner of a personal mailbox whose hints are
	 * shown), for the list of all inboxes in each of them, never in one this user may only read; starts of one mailbox wait
	 * for each other, so a double click or two editors never queue more than was shown. A check queued, waiting or running
	 * stays as it is; a result checked again stays shown until a new one replaces it. Nothing is sent here: the worker sends
	 * them when the daily limit leaves room. Moves nothing and changes no read state.
	 * @return int queued messages
	 * @throws DomainException MAIL_AI_BULK_NONE when nothing is left to check, MAIL_AI_BULK_CHANGED when the selection differs from the one shown,
	 * MAIL_AI_BULK_SHARE when the daily limit leaves no share for such checks
	 * @throws RuntimeException 404 (no member, no such check here), 403 (no edit permission)
	 */
	public function bulkStart(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, int $upto, string $digest): int
	{
		$id = $folder !== null ? (int)$folder['id'] : $mailboxId;
		$this->db->beginTransaction();
		try {
			$members = $id !== null ? [$id] : array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id')));
			if ($members) $this->db->fetchCol('SELECT id FROM mailbox WHERE clientid = ? AND id IN (' . implode(',', $members) . ') ORDER BY id FOR UPDATE', [$this->clientId]);
			$mailboxes = $this->bulkMailboxes($mailboxId, $folder);
			if (!$mailboxes || self::bulkKind($filter + self::filter([])) === null) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$editable = array_filter($mailboxes, static fn(array $mailbox) => (bool)$mailbox['canwork']);
			// As the worker requires: an active account of this home tenant (a deactivation at the same time came first or waits).
			if (!$editable || !$this->db->fetchOne('SELECT 1 FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$this->userId, $this->clientId]))
				throw new RuntimeException('MAIL_DENIED', 403);
			if (Mail_Service_Ai::bulkDaily(Mail_Service_Ai::access($this->db, $this->clientId)['daily']) === 0) throw new DomainException('MAIL_AI_BULK_SHARE');
			$selection = $this->bulkSelection($id === null ? 'all' : array_key_first($mailboxes), $this->bulkScope($editable, $filter, $zone), $filter, $zone, $upto);
			if (!$selection['ids']) throw new DomainException('MAIL_AI_BULK_NONE');
			if (!hash_equals($selection['digest'], $digest)) throw new DomainException('MAIL_AI_BULK_CHANGED');
			$now = gmdate('Y-m-d H:i:s');
			$taken = 0;
			$byMailbox = [];
			foreach ($this->db->fetchPairs('SELECT id, mailboxid FROM mailmessage WHERE clientid = ? AND id IN (' . implode(',', $selection['ids']) . ')', [$this->clientId]) as $message => $mailbox)
				$byMailbox[(int)$mailbox][] = (int)$message;
			ksort($byMailbox);
			foreach ($byMailbox as $mailbox => $messages) {
				$ids = implode(',', $messages);
				$this->db->insert('mailaibulk', ['clientid' => $this->clientId, 'mailboxid' => $mailbox, 'requestedby' => $this->userId, 'state' => 'active', 'created' => $now]);
				$bulk = (int)$this->db->lastInsertId();
				// A new generation: a late result of an earlier attempt is never taken over. A result checked again stays until a new one replaces it.
				$queued = $this->db->query("UPDATE mailai a JOIN mailmessage m ON m.clientid = a.clientid AND m.id = a.mailmessageid SET a.state = 'queued', a.origin = 'bulk', a.requestedby = ?,"
					. ' a.bulkid = ?, a.bulkstate = NULL, a.rawsha256 = m.rawsha256, a.generation = a.generation + 1, a.attempts = 0, a.nextattempt = NULL, a.error = NULL, a.detail = NULL, a.requested = ?, a.started = NULL, a.finished = NULL'
					. " WHERE a.clientid = ? AND a.mailmessageid IN ($ids) AND a.state NOT IN ('queued', 'waiting', 'running')", [$this->userId, $bulk, $now, $this->clientId])->rowCount();
				$queued += $this->db->query('INSERT IGNORE INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, bulkid, state, created, requested)'
					. " SELECT m.clientid, m.mailboxid, m.id, m.rawsha256, 'bulk', ?, ?, 'queued', ?, ? FROM mailmessage m WHERE m.clientid = ? AND m.id IN ($ids)",
					[$this->userId, $bulk, $now, $now, $this->clientId])->rowCount();
				$this->db->update('mailaibulk', ['total' => $queued] + ($queued ? [] : ['state' => 'done', 'finished' => $now]), ['id = ?' => $bulk]);
				$taken += $queued;
			}
			$this->db->commit();
			return $taken;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	/**
	 * Stops the active checks of existing messages of the mailbox, or with null of every mailbox of the list of all inboxes
	 * this user may edit (editors of a shared, the owner of a personal mailbox): their remaining queued messages are
	 * dropped. This is no revocation: new arrivals, requested checks, a call already under way (its result is kept while the
	 * rights still allow it) and results stay. @return int dropped messages
	 * @throws RuntimeException 404 (no member), 403 (no edit permission)
	 */
	public function bulkStop(?int $mailboxId): int
	{
		$select = $this->mailboxSelect()->columns(['type', 'owneruserid', 'canwork' => 'mu.canwork']);
		$mailboxes = $this->db->fetchAll($mailboxId !== null ? $select->where('b.id = ?', $mailboxId) : $select);
		$editable = array_map(static fn(array $mailbox) => (int)$mailbox['id'], array_filter($mailboxes, fn(array $mailbox) => $mailbox['type'] === 'personal' ? (int)$mailbox['owneruserid'] === $this->userId : (int)$mailbox['canwork']));
		if (!$mailboxes) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if (!$editable) throw new RuntimeException('MAIL_DENIED', 403);
		$this->db->beginTransaction();
		try {
			$ids = implode(',', array_map('intval', $this->db->fetchCol("SELECT id FROM mailaibulk WHERE clientid = ? AND mailboxid IN (" . implode(',', $editable) . ") AND state = 'active' FOR UPDATE", [$this->clientId])));
			$dropped = 0;
			if ($ids !== '') {
				$now = gmdate('Y-m-d H:i:s');
				$this->db->query("UPDATE mailaibulk SET state = 'stopped', finished = ?, finishedby = ? WHERE id IN ($ids)", [$now, $this->userId]);
				$dropped = $this->db->query("UPDATE mailai SET state = 'discarded', error = 'stopped', detail = NULL, finished = ? WHERE clientid = ? AND bulkid IN ($ids) AND origin = 'bulk' AND state IN ('queued', 'waiting')",
					[$now, $this->clientId])->rowCount();
			}
			$this->db->commit();
			return $dropped;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	/**
	 * Progress of the active checks of existing messages of these mailboxes, otherwise of the last ones ended within seven
	 * days: processed (with a result), manual (not sent to the AI, to be checked by a person), remaining (queued, waiting,
	 * running), skipped (dropped: stopped, or no
	 * longer allowed when its turn came) and failed, the failures by group (FAILURE_GROUPS: what happened and what helps),
	 * and why the remaining ones wait (none: no share with this daily limit, limit: the share of today's limit is used, paused).
	 * @return array{state: string, total: int, processed: int, manual: int, remaining: int, skipped: int, failed: int, failures: array<string, int>, finished: ?string, delay: ?string}|null
	 */
	private function bulkProgress(array $mailboxIds): ?array
	{
		if (!$mailboxIds) return null;
		$bulks = $this->db->fetchAll("SELECT id, state, total, created, requestedby, finished FROM mailaibulk WHERE clientid = ? AND mailboxid IN (" . implode(',', array_map('intval', $mailboxIds)) . ") AND (state = 'active' OR finished > ?) ORDER BY id DESC",
			[$this->clientId, gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
		if (!$bulks) return null;
		$active = array_values(array_filter($bulks, static fn(array $bulk) => $bulk['state'] === 'active'));
		// One stop or start ends or begins the checks of several mailboxes at once: they are shown together (ended ones by the
		// stop that ended them or by the start that began them, the same user at the same time, which may end in different seconds).
		$last = array_reduce($bulks, static fn(?array $newest, array $bulk) => $newest === null || $bulk['finished'] > $newest['finished'] ? $bulk : $newest);
		$bulks = $active ?: array_values(array_filter($bulks, static fn(array $bulk) => $bulk['finished'] === $last['finished']
			|| ($bulk['created'] === $last['created'] && $bulk['requestedby'] === $last['requestedby'])));
		$in = implode(',', array_map('intval', array_column($bulks, 'id')));
		// A message checked again on its own later counts with the outcome the check had for it (bulkstate).
		$counts = array_map('intval', $this->db->fetchPairs("SELECT COALESCE(bulkstate, state) AS outcome, COUNT(*) FROM mailai WHERE clientid = ? AND bulkid IN ($in) GROUP BY outcome", [$this->clientId]));
		$failures = [];
		foreach ($this->db->fetchPairs("SELECT error, COUNT(*) FROM mailai WHERE clientid = ? AND bulkid IN ($in) AND COALESCE(bulkstate, state) = 'failed' GROUP BY error", [$this->clientId]) as $error => $number) {
			$group = 'other';
			foreach (self::FAILURE_GROUPS as $name => $errors) if (in_array((string)$error, $errors, true)) $group = $name;
			$failures[$group] = ($failures[$group] ?? 0) + (int)$number;
		}
		$failures = array_filter(array_merge(array_fill_keys(array_keys(self::FAILURE_GROUPS), 0), $failures));
		$remaining = ($counts['queued'] ?? 0) + ($counts['waiting'] ?? 0) + ($counts['running'] ?? 0);
		$total = array_sum(array_map('intval', array_column($bulks, 'total')));
		// Messages no longer linked to the check (deleted, or detached by a later check of existing messages) are shown as such.
		return ['state' => $active ? 'active' : (in_array('stopped', array_column($bulks, 'state'), true) ? 'stopped' : 'done'), 'total' => $total, 'processed' => $counts['done'] ?? 0,
			'manual' => $counts['manual'] ?? 0, 'remaining' => $remaining, 'skipped' => $counts['discarded'] ?? 0, 'failed' => $counts['failed'] ?? 0, 'failures' => $failures, 'unknown' => max(0, $total - array_sum($counts)),
			'finished' => $active ? null : $bulks[0]['finished'], 'delay' => $active && $remaining ? Mail_Service_AiWorker::delay($this->db, $this->clientId, true) : null];
	}

	/**
	 * Replies to prepare on request for the open view of an INBOX list (one mailbox or all inboxes, with its rank and
	 * filters, over all pages): of its messages that expect a reply (the AI check of the current version asks for one, or
	 * people decided that we reply), those whose reply may be prepared for this user (ids: Mail_Service_Suggest::selectReason(),
	 * every condition of the automatic preparation but the time of its event), the earliest due first (due()), then the
	 * oldest; why the others are left out (excluded: reason => number); and the first ones that fit today (take: at most
	 * Mail_Service_Suggest::SELECT_MAX, within the share of the daily limit for such requests, Mail_Service_Ai::bulkDaily(),
	 * less the calls made today and the suggestions still waiting). The digest binds a start to exactly this selection up
	 * to the newest message $upto (null: as it is now). null outside the open view of an INBOX list. Reads only.
	 * @return ?array{count: int, ids: int[], take: int[], upto: int, digest: string, excluded: array<string, int>, room: int}
	 * @throws RuntimeException 404 when the user is no member of the mailbox named
	 */
	public function prepareOffer(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, ?int $upto = null): ?array
	{
		$filter += self::filter([]);
		if ($filter['view'] !== 'open' || $folder !== null && $folder['folder'] !== Mail_Service_Folders::INBOX || !$this->preparable($mailboxId)) return null;
		$select = $this->scoped($mailboxId, $folder, $filter, $zone)
			->joinLeft(['x' => 'mailaiaccess'], 'x.clientid = m.clientid', [])
			// The AI result only where its hints are shown to the user (aiExpected()): elsewhere only what people decided counts, and
			// nothing of a hidden result is named or counted.
			->joinLeft(['a' => 'mailai'], 'a.clientid = m.clientid AND a.mailmessageid = m.id AND a.rawsha256 = m.rawsha256 AND a.checked IS NOT NULL AND ' . $this->aiExpected(), [])
			->where("a.reply <=> 'ja' OR EXISTS (SELECT 1 FROM mailfollow f WHERE f.clientid = m.clientid AND f.mailmessageid = m.id AND f.userid = 0 AND f.need = 'reply')")
			->columns(['id' => 'm.id', 'reason' => new Zend_Db_Expr(Mail_Service_Suggest::selectReason($this->db, $this->userId)), 'due' => new Zend_Db_Expr($this->due($zone))])
			->order(new Zend_Db_Expr('due IS NULL, due, m.receivedutc, m.id'));
		if ($upto !== null) $select->where('m.id <= ' . $upto);
		[$ids, $excluded] = [[], []];
		foreach ($this->db->fetchAll($select) as $row) {
			if ($row['reason'] === '') $ids[] = (int)$row['id'];
			else $excluded[$row['reason']] = ($excluded[$row['reason']] ?? 0) + 1;
		}
		$upto ??= $ids ? max($ids) : 0;
		$place = $folder !== null ? (int)$folder['id'] : ($mailboxId ?? 'all');
		ksort($filter);
		$digest = hash('sha256', json_encode([$this->clientId, $this->userId, $place, $filter, $zone->getName(), $upto, $ids], JSON_THROW_ON_ERROR));
		$calls = (int)$this->db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = ? AND day = ?', [$this->clientId, gmdate('Y-m-d')]);
		$waiting = (int)$this->db->fetchOne("SELECT COUNT(*) FROM mailsuggest WHERE clientid = ? AND state = 'queued' AND text IS NULL", [$this->clientId]);
		$room = max(0, Mail_Service_Ai::bulkDaily((int)Mail_Service_Ai::access($this->db, $this->clientId)['daily']) - $calls - $waiting);
		return ['count' => count($ids), 'ids' => $ids, 'take' => array_slice($ids, 0, min($room, Mail_Service_Suggest::SELECT_MAX)), 'upto' => $upto, 'digest' => $digest, 'excluded' => $excluded, 'room' => $room];
	}

	// Whether replies can be prepared for this user in mailbox $mailboxId (null: any of the user's): the company switched the
	// preparation on, the mailbox's AI hints are shown (aiExpected()) and the user edits it with the send right (shared) or
	// owns it (personal). Otherwise neither the preparation (prepareOffer()) nor the filter prepared is offered.
	public function preparable(?int $mailboxId): bool
	{
		if (!Mail_Service_Ai::access($this->db, $this->clientId)['autosuggest']) return false;
		$select = $this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id')->limit(1)->where($this->aiExpected())
			->where("b.type = 'shared' AND mu.canwork = 1 AND mu.cansend = 1 OR b.type = 'personal' AND b.owneruserid = " . $this->userId);
		if ($mailboxId !== null) $select->where('b.id = ' . $mailboxId);
		return (bool)$this->db->fetchOne($select);
	}

	/**
	 * The next message with a reply prepared for this user and ready (filter prepared) in all of the user's inboxes, other
	 * than $except: the overdue and due first, then the oldest, as prepareOffer() orders them; null when there is none.
	 */
	public function nextPrepared(int $except, DateTimeZone $zone): ?int
	{
		$select = $this->scoped(null, null, self::filter(['view' => 'open', 'prepared' => '1']), $zone)->reset(Zend_Db_Select::COLUMNS)
			->columns(['id' => 'm.id'])->where('m.id <> ' . $except)->order([new Zend_Db_Expr($this->due($zone) . ' IS NULL'), new Zend_Db_Expr($this->due($zone)), 'm.receivedutc', 'm.id'])->limit(1);
		$id = $this->db->fetchOne($select);
		return $id !== false ? (int)$id : null;
	}

	/**
	 * Starts the preparation of the replies prepareOffer() showed: under the locks of the mailboxes of the place (in a fixed
	 * order) the selection up to the newest message shown ($upto) is read again; only when its digest still matches are the
	 * first ones that fit today queued for this user (Mail_Service_Suggest::select()), so a double click or a change in
	 * between never queues more or other replies than shown. Nothing is sent and nothing goes into a draft.
	 * @return array{queued: int, dropped: int}
	 * @throws DomainException MAIL_PREPARE_NONE (none left), MAIL_PREPARE_CHANGED (the selection changed), MAIL_PREPARE_LIMIT (no room today)
	 * @throws RuntimeException 404 (no member, not the open view of an INBOX list), 403 (no active account)
	 */
	public function prepareStart(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, int $upto, string $digest): array
	{
		$id = $folder !== null ? (int)$folder['id'] : $mailboxId;
		$this->db->beginTransaction();
		try {
			$members = $id !== null ? [$id] : array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id')));
			if ($members) $this->db->fetchCol('SELECT id FROM mailbox WHERE clientid = ? AND id IN (' . implode(',', $members) . ') ORDER BY id FOR UPDATE', [$this->clientId]);
			if (!$this->db->fetchOne('SELECT 1 FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$this->userId, $this->clientId])) throw new RuntimeException('MAIL_DENIED', 403);
			$offer = $this->prepareOffer($mailboxId, $folder, $filter, $zone, $upto);
			if ($offer === null) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if (!$offer['ids']) throw new DomainException('MAIL_PREPARE_NONE');
			if (!hash_equals($offer['digest'], $digest)) throw new DomainException('MAIL_PREPARE_CHANGED');
			if (!$offer['take']) throw new DomainException('MAIL_PREPARE_LIMIT');
			$messages = $this->db->fetchAssoc('SELECT id, mailboxid, rawsha256, workrevision FROM mailmessage WHERE clientid = ? AND id IN (' . implode(',', $offer['take']) . ')', [$this->clientId]);
			$result = (new Mail_Service_Suggest($this->db))->select(array_values(array_filter(array_map(static fn(int $message) => $messages[$message] ?? null, $offer['take']))));
			$this->db->commit();
			return $result;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	// Waiting checks older than this are close to their expiry (Mail_Service_AiWorker::EXPIRE, 24 hours).
	public const AI_EXPIRING = 72000;
	// What statistics() counts of the hints and of the messages without a result.
	public const STATISTIC_ORIGINS = ['auto', 'manual', 'select', 'bulk'];
	public const STATISTIC_FAILURES = ['service', 'access', 'answer', 'message', 'other', 'manual', 'unknown'];
	// The statistics end well before the request's time limit (statisticsUntil()), at the latest after this many seconds.
	public const STATISTIC_SECONDS = 25;

	/**
	 * When the statistics of a page request have to be counted: 5 seconds before its max_execution_time, at most
	 * STATISTIC_SECONDS (also where PHP has no limit or counts only its own CPU time, as on Linux, while a web server or
	 * proxy may end the request after 30 seconds).
	 */
	public static function statisticsUntil(): float
	{
		$limit = (int)ini_get('max_execution_time');
		return microtime(true) + min(self::STATISTIC_SECONDS, $limit > 0 ? max(1, $limit - 5) : self::STATISTIC_SECONDS);
	}

	/**
	 * A query of the statistics within the time left until $until (null: no limit): the server stops it then (MariaDB
	 * max_statement_time), and its end, or no time left, ends all statistics of the request (MAIL_AI_STATISTICS_TIMEOUT),
	 * so that no partial numbers are shown.
	 */
	public static function statisticsQuery(Zend_Db_Adapter_Abstract $db, string $sql, array $bind, ?float $until): array
	{
		if ($until === null) return $db->fetchAll($sql, $bind);
		$left = $until - microtime(true);
		if ($left < 0.5) throw new DomainException('MAIL_AI_STATISTICS_TIMEOUT');
		try {
			return $db->fetchAll(sprintf('SET STATEMENT max_statement_time = %.1F FOR ', $left) . $sql, $bind);
		} catch (Zend_Db_Statement_Exception $exception) {
			// 1969: the statement ran out of time (ER_STATEMENT_TIMEOUT).
			if ((int)($exception->getPrevious()?->errorInfo[1] ?? 0) === 1969) throw new DomainException('MAIL_AI_STATISTICS_TIMEOUT', 0, $exception);
			throw $exception;
		}
	}

	/**
	 * The AI hints of the mailboxes $mailboxIds of a tenant in numbers, read only, for the statistics (admin/ai and the
	 * mailbox page): results without a kind of response (old, replykind NULL as in rank() and candidates()) and with one (new) with the
	 * origin of the new ones, checks open, the new results by kind of response (a message may need several; needing counts
	 * each message once) and the messages without a result by group (FAILURE_GROUPS; other: an error of no group, manual:
	 * not sent to the AI, unknown: no cause stored). One query, within $until (statisticsQuery()); the caller has checked
	 * who may see these mailboxes.
	 * @return array<int, array{old: int, new: int, open: int, origins: array<string, int>, kinds: array<string, int>, needing: int, failures: array<string, int>}>
	 */
	public static function statistics(Zend_Db_Adapter_Abstract $db, int $clientId, array $mailboxIds, ?float $until = null): array
	{
		if (!$mailboxIds) return [];
		$new = 'checked IS NOT NULL AND replykind IS NOT NULL';
		$failed = "checked IS NULL AND state = 'failed'";
		$list = static fn(array $values): string => implode(', ', array_map([$db, 'quote'], $values));
		$columns = ['old' => 'checked IS NOT NULL AND replykind IS NULL', 'new' => $new, 'open' => "state IN ('queued', 'waiting', 'running')",
			'needing' => "$new AND replykind <> ''", 'kind_none' => "$new AND replykind = ''"];
		foreach (self::STATISTIC_ORIGINS as $origin) $columns['origin_' . $origin] = "$new AND origin = " . $db->quote($origin);
		foreach (Mail_Service_Ai::REPLY_KINDS as $kind) $columns['kind_' . $kind] = "$new AND FIND_IN_SET(" . $db->quote($kind) . ', replykind) > 0';
		foreach (self::FAILURE_GROUPS as $group => $errors) $columns['failure_' . $group] = "$failed AND error IN ({$list($errors)})";
		$columns += ['failure_other' => "$failed AND error NOT IN ({$list(array_merge(...array_values(self::FAILURE_GROUPS)))}) AND error <> ''",
			'failure_manual' => "checked IS NULL AND state = 'manual'", 'failure_unknown' => "$failed AND COALESCE(error, '') = ''"];
		$sums = implode(', ', array_map(static fn(string $name, string $condition) => "SUM($condition) AS $name", array_keys($columns), $columns));
		$rows = array_column(self::statisticsQuery($db, "SELECT mailboxid, $sums FROM mailai WHERE clientid = ? AND mailboxid IN (" . implode(',', array_map('intval', $mailboxIds)) . ') GROUP BY mailboxid',
			[$clientId], $until), null, 'mailboxid');
		$figures = [];
		foreach ($mailboxIds as $id) {
			$row = array_map('intval', $rows[(int)$id] ?? []);
			$pick = static function (string $prefix, array $keys) use ($row): array { $values = []; foreach ($keys as $key) $values[$key] = $row[$prefix . $key] ?? 0; return $values; };
			$figures[(int)$id] = ['old' => $row['old'] ?? 0, 'new' => $row['new'] ?? 0, 'open' => $row['open'] ?? 0, 'origins' => $pick('origin_', self::STATISTIC_ORIGINS),
				'kinds' => $pick('kind_', [...Mail_Service_Ai::REPLY_KINDS, 'none']), 'needing' => $row['needing'] ?? 0, 'failures' => $pick('failure_', self::STATISTIC_FAILURES)];
		}
		return $figures;
	}

	/**
	 * The statistics of one mailbox for its page (statistics() and the user's own reply suggestions there,
	 * Mail_Service_Suggest::statistics()), only where this user is a member and sees its hints (bulkMailboxes()); null otherwise
	 * or when nothing was checked there yet. Never the suggestions of another user. Within $until (statisticsQuery()).
	 */
	public function aiStatistics(int $mailboxId, ?float $until = null): ?array
	{
		try { $mailboxes = $this->bulkMailboxes($mailboxId, null); } catch (RuntimeException $exception) { return null; }
		if (!$mailboxes) return null;
		$figures = self::statistics($this->db, $this->clientId, [$mailboxId], $until)[$mailboxId];
		$suggestions = Mail_Service_Suggest::statistics($this->db, $this->clientId, [$mailboxId], $this->userId, $until)[$mailboxId];
		return $figures['old'] + $figures['new'] + $figures['open'] + array_sum($figures['failures']) + array_sum($suggestions['prepared']) + array_sum($suggestions['suggestionfailures']) ? $figures + $suggestions : null;
	}

	/**
	 * AI checks of the mailboxes of a place this user is a member of and sees the hints of (bulkMailboxes(): the mailbox,
	 * or with null every member mailbox; for a personal mailbox only its owner), in numbers only: messages with a result,
	 * checks open (queued or waiting) and running by origin (auto: new arrivals, manual: requested, select: ticked,
	 * bulk: existing messages), dropped in the last 30 days by reason, failed and to be checked by a person without a
	 * result by group (FAILURE_GROUPS), the end of the last check, waiting checks close to their expiry, and why the open
	 * ones wait: the background check does not run, the access is paused, or the daily limit of the company (or its share
	 * for ticked and existing messages) is used until the next UTC day. Never a sender, subject or a foreign mailbox; the
	 * company's limit only as reached or not.
	 * @return array{checked: int, open: int, running: int, skipped: int, failed: int, manual: int, origins: array<string, int>, reasons: array<string, int>, failures: array<string, int>, last: ?string, expiring: int, wait: ?string, until: ?string, worker: ?string}|null
	 *         null: no such mailbox or nothing checked here yet
	 */
	public function aiStatus(?int $mailboxId, ?array $folder = null): ?array
	{
		try { $mailboxes = $this->bulkMailboxes($mailboxId, $folder); } catch (RuntimeException $exception) { return null; }
		if (!$mailboxes) return null;
		$where = $this->db->quoteInto('clientid = ? AND mailboxid IN (' . implode(',', array_map('intval', array_keys($mailboxes))) . ')', $this->clientId);
		$recent = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
		$row = $this->db->fetchRow("SELECT COUNT(*) AS total, SUM(checked IS NOT NULL) AS checked, SUM(state IN ('queued', 'waiting')) AS open, SUM(state = 'running') AS running,"
			. " SUM(state = 'discarded' AND checked IS NULL AND COALESCE(finished, requested) >= ?) AS skipped, SUM(state = 'failed' AND checked IS NULL) AS failed, SUM(state = 'manual' AND checked IS NULL) AS manual,"
			. " SUM(state = 'waiting' AND requested < ?) AS expiring, MAX(IF(state IN ('done', 'failed', 'manual'), finished, NULL)) AS last FROM mailai WHERE $where",
			[$recent, gmdate('Y-m-d H:i:s', time() - self::AI_EXPIRING)]);
		if (!(int)$row['total']) return null;
		$status = array_map('intval', array_intersect_key($row, array_flip(['checked', 'open', 'running', 'skipped', 'failed', 'manual', 'expiring']))) + ['last' => $row['last'] ?: null];
		$status['origins'] = array_map('intval', $this->db->fetchPairs("SELECT origin, COUNT(*) FROM mailai WHERE $where AND state IN ('queued', 'waiting') GROUP BY origin ORDER BY origin"));
		$status['reasons'] = $status['skipped'] ? array_map('intval', $this->db->fetchPairs('SELECT ' . Mail_Service_AiWorker::skipped() . " AS reason, COUNT(*) FROM mailai a WHERE $where AND state = 'discarded' AND checked IS NULL"
			. ' AND COALESCE(finished, requested) >= ? GROUP BY reason ORDER BY reason', [$recent])) : [];
		$failures = [];
		foreach ($status['failed'] ? $this->db->fetchPairs("SELECT error, COUNT(*) FROM mailai WHERE $where AND state = 'failed' AND checked IS NULL GROUP BY error") : [] as $error => $number) {
			$group = 'other';
			foreach (self::FAILURE_GROUPS as $name => $errors) if (in_array((string)$error, $errors, true)) $group = $name;
			$failures[$group] = ($failures[$group] ?? 0) + (int)$number;
		}
		$status['failures'] = array_filter(array_merge(array_fill_keys(array_keys(self::FAILURE_GROUPS), 0), $failures));
		// Why open checks wait now: the first that holds of the background check, a pause of the access and the daily limit.
		$worker = (new Mail_Model_Worker($this->db))->ai();
		$status += ['wait' => null, 'until' => null, 'worker' => $worker['started']];
		if ($status['open']) {
			$daily = Mail_Service_AiWorker::delay($this->db, $this->clientId);
			// Only ticked and existing messages wait: they keep to the share of the daily limit for them.
			$share = !array_diff_key($status['origins'], ['select' => 0, 'bulk' => 0]) ? Mail_Service_AiWorker::delay($this->db, $this->clientId, true) : null;
			$pause = Mail_Service_AiWorker::pauses($this->db)[$this->clientId] ?? null;
			// The limits count per UTC day: they go on at the start of the next one. Computed from the UTC date, as
			// strtotime('tomorrow UTC') takes "tomorrow" of the default time zone (a day late after its midnight).
			$nextDay = gmdate('Y-m-d 00:00:00', time() + 86400);
			[$status['wait'], $status['until']] = match (true) {
				$worker['state'] !== 'active' => ['worker', null],
				$pause !== null => ['paused', gmdate('Y-m-d H:i:s', $pause['until'])],
				$daily === 'limit' => ['limit', $nextDay],
				$share === 'limit' => ['share', $nextDay],
				$share === 'none' => ['none', null],
				default => [null, null] };
		}
		return $status;
	}

	/**
	 * Overview of the open view of the list (place and filter over all pages): messages per rank, the newest message id
	 * (the review mark a finished review stores), the open ones that arrived before this user's last review when only newer
	 * ones are listed, the time of that review, and per mailbox the unread messages still without AI result whose check can
	 * be started there (with the existing check of existing messages; nothing is requested here).
	 * @return array{ranks: array<int, int>, upto: int, older: int, reviewed: ?string, unchecked: array<int, int>}
	 */
	public function triage(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): array
	{
		$filter = ['view' => 'open', 'group' => '', 'rank' => ''] + $filter + self::filter([]);
		$select = $this->scoped($mailboxId, $folder, $filter, $zone);
		$ranks = $this->ranks($mailboxId, $folder, $filter, $zone);
		$reviewed = $this->reviewed($mailboxId, $folder);
		$older = $filter['since'] ? (int)$this->db->fetchOne($this->scoped($mailboxId, $folder, ['since' => false] + $filter, $zone)->columns(['total' => new Zend_Db_Expr('COUNT(*)')])) - array_sum($ranks) : 0;
		$unchecked = Mail_Service_Ai::enabled($this->clientId) ? array_map('intval', $this->db->fetchPairs((clone $select)->columns(['m.mailboxid', 'total' => new Zend_Db_Expr('COUNT(*)')])
			->where($this->aiExpected())->where("ait.id IS NULL OR ait.state = 'discarded' AND ait.checked IS NULL")->where('m.serverremoved IS NULL AND m.serverdeleted IS NULL')->group('m.mailboxid'))) : [];
		$upto = (int)$this->db->fetchOne($this->scoped($mailboxId, $folder, ['view' => '', 'since' => false] + $filter, $zone)->columns(['upto' => new Zend_Db_Expr('COALESCE(MAX(m.id), 0)')]));
		return ['ranks' => $ranks, 'upto' => $upto, 'older' => $older, 'reviewed' => $reviewed, 'unchecked' => $unchecked];
	}

	// The time of this user's last finished review of the place (review()), NULL before the first.
	private function reviewed(?int $mailboxId, ?array $folder): ?string
	{
		$boxes = $folder !== null || $mailboxId !== null ? [$folder !== null ? (int)$folder['id'] : $mailboxId] : array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id')));
		return ($boxes ? $this->db->fetchOne('SELECT MAX(reviewed) FROM mailreview WHERE clientid = ? AND userid = ? AND mailboxid IN (' . implode(',', $boxes) . ')', [$this->clientId, $this->userId]) : null) ?: null;
	}

	/**
	 * Messages of the list (place and filter over all pages, as start() counts them) that are neither open nor to tidy up:
	 * done ones and pure information, each its number; one grouped read. @return array{information: int, done: int}
	 */
	public function settled(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): array
	{
		$filter = ['view' => '', 'rank' => '', 'group' => '', 'rest' => false] + $filter + self::filter([]);
		$select = $this->viewJoins($this->scoped($mailboxId, $folder, $filter, $zone))->columns(['done' => new Zend_Db_Expr($this->done()), 'total' => new Zend_Db_Expr('COUNT(*)')])
			->where('NOT (m.fromaddress <=> b.address)')->where($this->tidyKind() . ' IS NULL')->where('NOT COALESCE(' . $this->openable($zone) . ' AND ' . $this->rank($zone) . ' > 0, 0)')->group('done');
		$numbers = array_map('intval', $this->db->fetchPairs($select));
		return ['information' => $numbers[0] ?? 0, 'done' => $numbers[1] ?? 0];
	}

	/** The number of actual open tasks among the open messages per rank of ranks() (TASK_RANKS), the first number of the views. */
	public static function tasks(array $ranks): int
	{
		return array_sum(array_intersect_key($ranks, array_flip(self::TASK_RANKS)));
	}

	/**
	 * The rank of one message of the INBOX of its mailbox in the open view (Was ist offen?), null when it is not open there:
	 * where a decision taken in its row has put it.
	 */
	public function rankOf(array $message, DateTimeZone $zone): ?int
	{
		$filter = ['view' => 'open', 'group' => '', 'rank' => ''] + self::filter([]);
		$rank = $this->db->fetchOne($this->scoped((int)$message['mailboxid'], null, $filter, $zone, false, [(int)$message['id']])->columns(['openrank' => new Zend_Db_Expr($this->rank($zone))]));
		return $rank !== false && (int)$rank > 0 ? (int)$rank : null;
	}

	/**
	 * The row of a message (from message()) in the open view of the INBOX (Was ist offen?) as a page of that view reads it
	 * (rows()), with what its decisions need (index/decisions.phtml), for those who may decide: the owner of a personal,
	 * editors of a shared mailbox; null when it is not open there, and for readers without a query. One query.
	 */
	public function openRow(array $message, DateTimeZone $zone): ?array
	{
		if (!($message['mailboxtype'] === 'personal' ? (int)$message['owneruserid'] === $this->userId : $message['canwork'])) return null;
		$filter = ['view' => 'open', 'group' => '', 'rank' => ''] + self::filter([]);
		return $this->rows($this->scoped(null, null, $filter, $zone, false, [(int)$message['id']])->having('openrank > 0'), $zone, true, $filter, 1, 0)[0] ?? null;
	}

	/**
	 * Open messages of the list per rank (rank => number), each exactly the messages the list narrowed to that rank shows.
	 * @return array<int, int>
	 */
	public function ranks(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): array
	{
		$filter = ['view' => 'open', 'group' => '', 'rank' => ''] + $filter + self::filter([]);
		$ranks = array_map('intval', $this->db->fetchPairs($this->scoped($mailboxId, $folder, $filter, $zone, false)->columns(['openrank' => new Zend_Db_Expr($this->rank($zone)), 'total' => new Zend_Db_Expr('COUNT(*)')])->group('openrank')));
		unset($ranks[0]);
		ksort($ranks);
		return $ranks;
	}

	/**
	 * Previews of listed messages from their stored text in one query: never the mail file, the mail server or the AI, and
	 * no change of the read state. The sender's own words without quoted history, signature and a bare greeting, as plain
	 * text: a line of at most PREVIEW_LINE characters and, when there is more, a text of at most PREVIEW characters.
	 * A message with attachments and no text of its own says so. HTML source sent as plain text shows its visible text.
	 * Own text with credentials or a code (the check before the AI) where the preview comes from is not shown: secret says
	 * so (PREVIEW_MARGIN). Only messages of this tenant.
	 * @param list<int> $ids messages the user may see (rows of a list)
	 * @return array<int, array{line: string, more: string, attachment: bool, secret: bool}>
	 */
	public function previews(array $ids): array
	{
		$ids = array_values(array_unique(array_map('intval', $ids)));
		if (!$ids) return [];
		$rows = $this->db->fetchAll("SELECT m.id, " . self::files() . " AS attachmentcount, LEFT(COALESCE(m.bodytext, ''), 8000) AS text, IF(COALESCE(m.bodytext, '') = '', LEFT(COALESCE(m.bodyhtml, ''), 30000), '') AS html"
			. ' FROM mailmessage m WHERE clientid = ? AND id IN (' . implode(',', $ids) . ')', [$this->clientId]);
		$previews = [];
		foreach ($rows as $row) $previews[(int)$row['id']] = self::preview((string)$row['text'], (string)$row['html'], (int)$row['attachmentcount']);
		return $previews;
	}

	/** @return array{line: string, more: string, attachment: bool, secret: bool} */
	public static function preview(string $text, string $html, int $attachments): array
	{
		$own = Mail_Service_Ai::own(Mail_Service_Ai::plain(trim($text) !== '' ? $text : Mail_Service_Ai::visible($html)));
		$shown = preg_match('/^(?:[\p{Cc}\p{Cf}\s]*+[^\p{Cc}\p{Cf}\s]){1,' . (self::PREVIEW + self::PREVIEW_MARGIN) . '}/u', $own, $lead) === 1
			? $lead[0] . mb_substr(substr($own, strlen($lead[0])), 0, self::PREVIEW_MARGIN, 'UTF-8') : $own;
		if (Mail_Service_Ai::secret($shown)) return ['line' => '', 'more' => '', 'attachment' => false, 'secret' => true];
		$lines = preg_split('/\R/u', $own) ?: [];
		// The closing formula that ends the own text says nothing about the matter either.
		if ($lines && preg_match(Mail_Service_Language::line(Mail_Service_Language::CLOSING), (string)end($lines))) array_pop($lines);
		$text = implode("\n", $lines);
		// A greeting on a line of its own says nothing about the matter.
		$text = preg_replace(Mail_Service_Language::line(Mail_Service_Language::GREETING, '', '\b[^\n]{0,60}\n'), '', $text, 1) ?? '';
		$text = trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $text) ?? '');
		if ($text === '') return ['line' => '', 'more' => '', 'attachment' => $attachments > 0, 'secret' => false];
		$cut = static fn(int $length) => mb_strlen($text, 'UTF-8') > $length ? rtrim(mb_substr($text, 0, $length - 1, 'UTF-8')) . '…' : $text;
		$line = $cut(self::PREVIEW_LINE);
		return ['line' => $line, 'more' => $line !== $text ? $cut(self::PREVIEW) : '', 'attachment' => false, 'secret' => false];
	}

	/**
	 * Tidy-up groups of the list (place and filter over all pages), largest first, at most TIDY_GROUPS: mailbox, kind, key,
	 * number of messages, unread ones, the period, the latest sender and the subjects of the three latest messages. A single
	 * message is a group of its own: every candidate counts, the groups only help with many of one sender. $limit 0 gives
	 * only the numbers. single: the number of candidates to check (view single, tidyDoubt()), part of their groups.
	 * @return array{groups: list<array>, count: int, total: int, more: int, single: int}
	 */
	public function tidy(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, int $limit = self::TIDY_GROUPS): array
	{
		$select = $this->scoped($mailboxId, $folder, ['view' => 'tidy', 'group' => '', 'rank' => ''] + $filter + self::filter([]), $zone);
		$grouped = (clone $select)->columns(['m.mailboxid', 'kind' => new Zend_Db_Expr($this->tidyKind()), 'gkey' => new Zend_Db_Expr($this->tidyKey()), 'total' => new Zend_Db_Expr('COUNT(*)'),
				'unread' => new Zend_Db_Expr('SUM(COALESCE(r.seen, m.seenatimport) = 0)'), 'first' => new Zend_Db_Expr('MIN(m.receivedutc)'), 'last' => new Zend_Db_Expr('MAX(m.receivedutc)'),
				'latest' => new Zend_Db_Expr('MAX(m.id)'), 'mailbox' => new Zend_Db_Expr('MIN(b.name)')])
			->group(['m.mailboxid', 'kind', 'gkey']);
		[$count, $sum] = array_map('intval', array_values($this->db->fetchRow('SELECT COUNT(*), COALESCE(SUM(total), 0) FROM (' . $grouped->assemble() . ') g', [], Zend_Db::FETCH_NUM)));
		$single = (int)$this->db->fetchOne($this->scoped($mailboxId, $folder, ['view' => 'single', 'group' => '', 'rank' => ''] + $filter + self::filter([]), $zone)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		$groups = $count && $limit > 0 ? $this->db->fetchAll($grouped->order(['total DESC', 'latest DESC'])->limit($limit)) : [];
		foreach ($groups as &$group) {
			$group['id'] = $group['mailboxid'] . '.' . $group['kind'] . '.' . $group['gkey'];
			$group['examples'] = $this->db->fetchAll($this->scoped((int)$group['mailboxid'], null, ['view' => 'tidy', 'group' => $group['id']] + $filter + self::filter([]), $zone)
				->columns(['m.subject', 'm.fromname', 'm.fromaddress', 'm.receivedutc'])->order(['m.receivedutc DESC', 'm.id DESC'])->limit(3));
		}
		return ['groups' => $groups, 'count' => $count, 'total' => $sum, 'more' => max(0, $count - count($groups)), 'single' => $single];
	}

	/**
	 * Finishes this user's review of the list's place (one INBOX or all): per mailbox, messages up to $upto (the newest id
	 * the list showed) count as seen in a review; later arrivals stay new. A review never goes back. Opening, retrieving and
	 * colleagues' work do not change it. @return int mailboxes whose review moved on
	 */
	public function review(?int $mailboxId, ?array $folder, int $upto): int
	{
		$select = $this->scoped($mailboxId, $folder, [], new DateTimeZone('UTC'))->where('m.id <= ?', $upto)->group('m.mailboxid')
			->columns(['m.clientid', 'userid' => new Zend_Db_Expr((string)$this->userId), 'm.mailboxid', 'lastid' => new Zend_Db_Expr('MAX(m.id)'), 'reviewed' => new Zend_Db_Expr($this->db->quote(gmdate('Y-m-d H:i:s')))]);
		return $this->db->query('INSERT INTO mailreview (clientid, userid, mailboxid, lastid, reviewed) ' . $select->assemble()
			. ' ON DUPLICATE KEY UPDATE reviewed = IF(VALUES(lastid) > mailreview.lastid, VALUES(reviewed), mailreview.reviewed), lastid = GREATEST(mailreview.lastid, VALUES(lastid))')->rowCount();
	}

	/**
	 * Tidy-up state of a readable message (message()) for its page: kind, basis and what to check (tidyDoubt()) when it is
	 * suggested, otherwise why one that looks like mass mail is not (tidyHold()); all NULL outside the INBOX and for own
	 * messages. markable: this user may mark it (flag()).
	 * unclear: the fields of the AI result left unclear that the doubt names (doubtKeys()).
	 * @return array{kind: ?string, basis: ?string, doubt: ?string, unclear: string[], hold: ?string, markable: bool}
	 */
	public function tidyState(array $message): array
	{
		$none = ['kind' => null, 'basis' => null, 'doubt' => null, 'unclear' => [], 'hold' => null, 'markable' => false];
		if (!in_array($message['folder'], [null, Mail_Service_Folders::INBOX], true)) return $none;
		$row = $this->db->fetchRow($this->db->select()->from(['m' => 'mailmessage'], [])->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->joinLeft(['ait' => 'mailai'], 'ait.clientid = m.clientid AND ait.mailmessageid = m.id', [])
			->joinLeft(['mf' => 'mailfollow'], 'mf.clientid = m.clientid AND mf.mailmessageid = m.id AND mf.userid = 0', [])
			->joinLeft(['mp' => 'mailfollow'], $this->db->quoteInto('mp.clientid = m.clientid AND mp.mailmessageid = m.id AND mp.userid = ?', $this->userId), [])
			->columns(['kind' => new Zend_Db_Expr('IF(m.fromaddress <=> b.address, NULL, ' . $this->tidyKind() . ')'), 'basis' => new Zend_Db_Expr($this->tidyBasis()), 'doubt' => new Zend_Db_Expr($this->tidyDoubt()), 'unclear' => new Zend_Db_Expr($this->tidyUnclear()), 'hold' => new Zend_Db_Expr($this->tidyHold()), 'owner' => 'b.owneruserid', 'own' => new Zend_Db_Expr('m.fromaddress <=> b.address')])
			->where('m.clientid = ?', $this->clientId)->where('m.id = ?', (int)$message['id']));
		if (!$row) return $none;
		$markable = !(int)$row['own'] && ($message['mailboxtype'] === 'personal' ? (int)$row['owner'] === $this->userId : (bool)$message['canwork']);
		$doubt = $row['kind'] !== null ? $this->doubtFor($row['doubt']) : null;
		return ['kind' => $row['kind'], 'basis' => $row['kind'] !== null ? $row['basis'] : null, 'doubt' => $doubt, 'unclear' => $doubt !== null ? self::unclearFields($row['unclear']) : [], 'hold' => $row['hold'], 'markable' => $markable];
	}

	// A doubt as this user may read it: a known contact or its company is named only to users who may see contacts.
	public function doubtFor(?string $doubt): ?string
	{
		return in_array($doubt, ['contact', 'company'], true) && !$this->links()->allowed('contact') ? 'unchecked' : $doubt;
	}

	private static function unclearFields(?string $fields): array
	{
		return $fields === null || $fields === '' ? [] : explode(',', $fields);
	}

	/**
	 * Text keys that name why a candidate is to check (TIDY_DOUBTS), with the fields the AI left unclear (tidyUnclear()):
	 * "Frist genannt – Aktionsende?" with "Dringlichkeit unklar"; an unclear result by its fields where known. Before a check
	 * (contact, unchecked) there is no AI result to name. @param string[] $unclear @return string[]
	 */
	public static function doubtKeys(string $doubt, array $unclear): array
	{
		$fields = in_array($doubt, ['contact', 'company', 'unchecked'], true) ? [] : array_map(static fn(string $field) => 'MAIL_TIDY_DOUBT_' . strtoupper($field), $unclear);
		return $doubt === 'unclear' && $fields ? $fields : array_merge(['MAIL_TIDY_DOUBT_' . strtoupper($doubt)], $fields);
	}

	/**
	 * Marks a message (MARKS): important keeps it out of the tidy-up suggestions and lists it as open, keep only keeps it out
	 * of them (a person decided it is no mass mail; a later AI check does not change that), tidy suggests it for tidying and
	 * ends it in the open view (a person decided it is; work on it, an ERP assignment or a matter still keep it), done ends it in the open view of
	 * a personal mailbox, clear removes the mark (the message may be suggested again). Personal mailboxes: their owner;
	 * shared ones: active members with the edit permission, for every member, and not done (their requests are done through
	 * the processing state). The change is logged with who made it; the membership is read again with a lock in the same
	 * transaction, so one withdrawn meanwhile changes nothing. The mark changes nothing on the mail server.
	 * @throws RuntimeException 404 (not visible, invalid mark, tidy for an own message or outside the INBOX), 403 (no permission)
	 */
	public function flag(int $id, string $mark): void
	{
		if (!in_array($mark, self::MARKS, true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$message = $this->message($id);
		$personal = $message['mailboxtype'] === 'personal';
		if ($personal ? !$this->db->fetchOne("SELECT 1 FROM mailbox WHERE clientid = ? AND id = ? AND owneruserid = ? AND type = 'personal'", [$this->clientId, (int)$message['mailboxid'], $this->userId])
			: !$this->db->fetchOne('SELECT 1 FROM mailmessage m WHERE m.clientid = ? AND m.id = ? AND ' . $this->editor((string)$this->userId), [$this->clientId, $id])) throw new RuntimeException('MAIL_DENIED', 403);
		if ($mark === 'done' && !$personal) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		// Tidying up is a decision on a received message of the INBOX, as tidyState() offers it; never on an own one.
		if ($mark === 'tidy' && (!in_array($message['folder'], [null, Mail_Service_Folders::INBOX], true) || $this->db->fetchOne('SELECT 1 FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid'
			. ' WHERE m.clientid = ? AND m.id = ? AND m.fromaddress <=> b.address', [$this->clientId, $id]))) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->db->beginTransaction();
		try {
			$member = $this->db->fetchOne('SELECT canwork FROM mailboxuser WHERE clientid = ? AND mailboxid = ? AND userid = ? LOCK IN SHARE MODE', [$this->clientId, (int)$message['mailboxid'], $this->userId]);
			if ($member === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if (!$personal && !(int)$member) throw new RuntimeException('MAIL_DENIED', 403);
			$this->db->update('mailmessage', $mark === 'clear' ? ['mark' => null, 'markby' => $this->userId, 'marked' => gmdate('Y-m-d H:i:s')]
				: ['mark' => $mark, 'markby' => $this->userId, 'marked' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->logChange($id, 'mark', $mark);
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	/**
	 * "Behalten" for each tidy group shown (start view and overview) in whose mailbox this user may mark (flag()): its
	 * messages without a mark up to the newest one now, bound by a digest like groupMoves(), so a click keeps exactly what
	 * the page counted; messages a person marked keep their mark. With $mark release: "Freigeben" of the messages of the
	 * group that are to check only because their series is not checked yet (keepSelection()).
	 * @return array<string, array{count: int, upto: int, digest: string}>
	 */
	public function groupKeeps(array $groups, array $filter, DateTimeZone $zone, string $mark = 'keep'): array
	{
		$keeps = $may = [];
		foreach ($groups as $group) {
			$mailbox = (int)$group['mailboxid'];
			if (!($may[$mailbox] ??= $this->marker($mailbox, false))) continue;
			$selection = $this->keepSelection(['view' => 'tidy', 'group' => $group['id'], 'rank' => ''] + $filter, $zone, null, $mark);
			if ($selection['count'] > 0 && $selection['count'] <= Mail_Service_Move::MAX) $keeps[$group['id']] = array_diff_key($selection, ['ids' => 1]);
		}
		return $keeps;
	}

	/**
	 * Keeps the messages of a tidy group as groupKeeps() offered them (filter with view tidy and its group, $upto, $digest):
	 * each gets the mark ($mark: keep, or release) and its log entry, in one transaction with the membership read again
	 * under a lock. A group that changed meanwhile marks nothing. Released messages are then part of "all" and of moving
	 * the group; every other doubt, hold and the checks before each command still apply (Mail_Service_Move::protected()).
	 * @return list<int> the messages marked
	 * @throws DomainException MAIL_KEEP_CHANGED; RuntimeException 404 (no such group or mark, no member), 403 (no permission)
	 */
	public function keepGroup(array $filter, DateTimeZone $zone, int $upto, string $digest, string $mark = 'keep'): array
	{
		$filter += self::filter([]);
		if ($filter['view'] !== 'tidy' || $filter['group'] === '' || !in_array($mark, self::GROUP_MARKS, true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->db->beginTransaction();
		try {
			$this->marker((int)strtok($filter['group'], '.'), true);
			$selection = $this->keepSelection($filter, $zone, $upto, $mark);
			if (!$selection['ids'] || $selection['count'] > Mail_Service_Move::MAX || !hash_equals($selection['digest'], $digest)) throw new DomainException('MAIL_KEEP_CHANGED');
			// A message marked meanwhile by someone else: nothing is marked.
			if ($this->db->update('mailmessage', ['mark' => $mark, 'markby' => $this->userId, 'marked' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => $this->clientId, 'id IN (?)' => $selection['ids'], self::unmarked($mark)]) !== count($selection['ids']))
				throw new DomainException('MAIL_KEEP_CHANGED');
			foreach ($selection['ids'] as $id) $this->logChange($id, 'mark', $mark);
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
		return $selection['ids'];
	}

	/**
	 * Undoes keepGroup() for the messages it marked ($ids from this user's session): only those still marked $mark by this
	 * user, in mailboxes where the user may still mark; each mark removed is logged. @return int messages no longer marked
	 */
	public function unkeep(array $ids, string $mark = 'keep'): int
	{
		if (!in_array($mark, self::GROUP_MARKS, true)) return 0;
		$ids = array_values(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0));
		if (!$ids) return 0;
		$this->db->beginTransaction();
		try {
			$rows = $this->db->fetchPairs($this->scoped(null, null, [], new DateTimeZone('UTC'))->columns(['m.id', 'm.mailboxid'])->where('m.id IN (?)', $ids));
			$cleared = $may = [];
			// Only a mark the user set and nobody changed since: the update itself checks it.
			foreach ($rows as $id => $mailbox) if (($may[(int)$mailbox] ??= $this->marker((int)$mailbox, true, false))
				&& $this->db->update('mailmessage', ['mark' => null, 'markby' => $this->userId, 'marked' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => $this->clientId, 'id = ?' => (int)$id, 'mark = ?' => $mark, 'markby = ?' => $this->userId]) === 1) {
				$this->logChange((int)$id, 'mark', 'clear');
				$cleared[] = (int)$id;
			}
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
		return count($cleared);
	}

	/**
	 * Whether this user may mark messages of the mailbox (flag()): its owner, or a member with the edit permission of a
	 * shared one. With $lock the membership is read with a lock (inside a transaction) and, with $refuse, a refusal throws.
	 * @throws RuntimeException 404 (no member), 403 (no permission)
	 */
	private function marker(int $mailboxId, bool $lock, bool $refuse = true): bool
	{
		$row = $this->db->fetchRow('SELECT b.type, b.owneruserid, mu.canwork FROM mailbox b JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id AND mu.userid = ?'
			. ' JOIN user u ON u.id = mu.userid AND u.clientid = mu.clientid AND u.activated = 1 AND u.deleted = 0'
			. ' WHERE b.clientid = ? AND b.id = ? AND b.deleted = 0' . ($lock ? ' LOCK IN SHARE MODE' : ''), [$this->userId, $this->clientId, $mailboxId]);
		$may = $row && ($row['type'] === 'personal' ? (int)$row['owneruserid'] === $this->userId : (int)$row['canwork'] === 1);
		if (!$may && $lock && $refuse) throw $row ? new RuntimeException('MAIL_DENIED', 403) : new RuntimeException('MAIL_NOT_FOUND', 404);
		return $may;
	}

	/**
	 * Messages of a tidy group a mark of GROUP_MARKS takes (filter with its group), up to the newest id $upto (null: now),
	 * newest first, with a digest over tenant, user, mark, filter, zone, $upto and the ordered ids, like moveSelection():
	 * to keep, those without a mark or released; to release, those without a mark whose only doubt is a series not checked
	 * yet (tidyDoubt() unchecked), never one with files, a deadline, an unclear result or a sign of business.
	 * @return array{count: int, upto: int, digest: string, ids: list<int>}
	 */
	private function keepSelection(array $filter, DateTimeZone $zone, ?int $upto, string $mark = 'keep'): array
	{
		$filter += self::filter([]);
		$select = $this->scoped((int)strtok($filter['group'], '.'), null, $filter, $zone)->where(self::unmarked($mark, 'm.'));
		if ($mark === 'release') $select->where($this->tidyDoubt() . " = 'unchecked'");
		if ($upto !== null) $select->where('m.id <= ?', $upto);
		$ids = array_map('intval', $this->db->fetchCol((clone $select)->columns('m.id')->order('m.id DESC')->limit(Mail_Service_Move::MAX + 1)));
		$count = count($ids) > Mail_Service_Move::MAX ? (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')])) : count($ids);
		$upto ??= $ids[0] ?? 0;
		ksort($filter);
		$digest = hash('sha256', json_encode([$this->clientId, $this->userId, $mark, $filter, $zone->getName(), $upto, $count, implode(',', $ids)], JSON_THROW_ON_ERROR));
		return ['count' => $count, 'upto' => $upto, 'digest' => $digest, 'ids' => $ids];
	}

	// The marks a group mark replaces: keep also a release, release none.
	private static function unmarked(string $mark, string $alias = ''): string
	{
		return $mark === 'keep' ? "({$alias}mark IS NULL OR {$alias}mark = 'release')" : "{$alias}mark IS NULL";
	}

	/**
	 * The delivery report message $message is (deliveryreport): what it says, each recipient with its action and status
	 * code as read from the stored original, and the reported message (deliveryfor) when exactly one of the mailbox has
	 * its Message-ID and the user may read it; null for no report. A hint only: nothing of the reported message changes.
	 * @return ?array{report: string, recipients: list<array{recipient: string, action: string, status: ?string}>, reported: ?int}
	 */
	public function delivery(array $message): ?array
	{
		if ($message['deliveryreport'] === null) return null;
		try { $recipients = DEEC_Mail_Parser::parse(self::original($message))['delivery']['recipients']; }
		catch (Exception $exception) { $recipients = []; }
		$reported = $message['deliveryfor'] === null ? [] : array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->join(['m' => 'mailmessage'], 'm.clientid = b.clientid AND m.mailboxid = b.id', ['m.id'])
			->where('m.mailboxid = ?', (int)$message['mailboxid'])->where('m.messageid = ?', $message['deliveryfor'])->where($this->visible())->limit(2)));
		return ['report' => $message['deliveryreport'], 'recipients' => $recipients, 'reported' => count($reported) === 1 ? $reported[0] : null];
	}

	/**
	 * Delivery reports about message $message or about our reply to it (sent through DEWAWI, or a message of the mailbox from
	 * its own address that refers to it, as replied() finds them), in its mailbox and readable for the user: by the Message-ID
	 * the report names (deliveryfor), never by its subject or sender. Newest first, at most five.
	 * @return list<array{id: int, report: string, receivedutc: string}>
	 */
	public function deliveryReports(array $message): array
	{
		$replies = (string)$message['messageid'] === '' ? [] : $this->db->fetchCol('SELECT o.messageid FROM mailmessage o JOIN mailbox ob ON ob.clientid = o.clientid AND ob.id = o.mailboxid'
			. ' WHERE o.clientid = ? AND o.mailboxid = ? AND o.inreplyto = ? AND o.fromaddress = ob.address AND o.messageid IS NOT NULL LIMIT 20', [$this->clientId, (int)$message['mailboxid'], $message['messageid']]);
		$ids = array_values(array_filter(array_map('strval', [$message['messageid'], ...$replies, ...$this->db->fetchCol("SELECT messageid FROM mailsend WHERE clientid = ? AND mailboxid = ? AND sourceid = ?"
			. " AND state IN ('accepted', 'partial') AND messageid IS NOT NULL LIMIT 20", [$this->clientId, (int)$message['mailboxid'], (int)$message['id']])]), static fn(string $id) => $id !== ''));
		if (!$ids) return [];
		return array_map(static fn(array $row) => ['id' => (int)$row['id'], 'report' => $row['deliveryreport'], 'receivedutc' => $row['receivedutc']], $this->db->fetchAll($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)
			->join(['m' => 'mailmessage'], 'm.clientid = b.clientid AND m.mailboxid = b.id', ['m.id', 'm.deliveryreport', 'm.receivedutc'])->where('m.mailboxid = ?', (int)$message['mailboxid'])
			->where('m.deliveryfor IN (?)', $ids)->where('m.deliveryreport IS NOT NULL')->where($this->visible())->order(['m.receivedutc DESC', 'm.id DESC'])->limit(5)));
	}

	/** @return array{filename: string, contenttype: string, content: string, message: int} */
	public function attachment(int $id): array
	{
		$attachment = $this->db->fetchRow('SELECT mailmessageid, ordering, filename, contenttype, size, sha256 FROM mailattachment WHERE id = ? AND clientid = ?', [$id, $this->clientId]);
		if (!$attachment) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$message = $this->message((int)$attachment['mailmessageid']);
		$part = self::part(DEEC_Mail_Parser::parse($this->original($message), true)['attachments'], $attachment);
		if (!$part) throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404);
		// Bytes that cannot be proven identical to the sent file are never delivered.
		if (!$part['exact']) throw new RuntimeException('MAIL_ATTACHMENT_UNVERIFIED', 409);
		return ['filename' => $attachment['filename'], 'contenttype' => $attachment['contenttype'], 'content' => $part['content'], 'message' => (int)$attachment['mailmessageid']];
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


	/**
	 * Moving messages of the list on the mail server (E4.3), offered for a list of one mailbox the user may move in
	 * (Mail_Service_Move::allowed()): the mailbox, whether it is shared (a move changes it for every member), the folder
	 * the listed messages are in, the target roles, the number of messages over all pages up to the newest one now ($upto)
	 * and a digest of exactly this set, which a move of all must match. Of a list to tidy up the candidates to check
	 * (tidyDoubt()) are no part of all, only counted (doubts): each is added by a tick. Its part to check (view single)
	 * offers the move of the whole list, so a selection stays when the view changes. null where no move is offered.
	 * @return array{mailbox: int, name: string, shared: bool, source: string, targets: list<string>, count: int, doubts: int, upto: int, digest: string, token: string}|null
	 */
	public function moveOffer(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone): ?array
	{
		$filter = self::moveFilter($filter);
		if ($mailboxId === null && $folder === null && $filter['group'] === '') {
			$all = $this->moveAll($filter, $zone, null);
			return $all ? ['mailbox' => null, 'mailboxes' => array_column($all['places'], 'id'), 'name' => count($all['places']) === 1 ? $all['places'][0]['name'] : null, 'shared' => $all['shared'], 'source' => Mail_Service_Folders::INBOX, 'targets' => $all['targets'],
				'count' => $all['count'], 'doubts' => $all['doubts'], 'upto' => $all['upto'], 'digest' => $all['digest'], 'left' => $all['left'], 'token' => bin2hex(random_bytes(16))] : null;
		}
		$place = $this->movePlace($mailboxId, $folder, $filter);
		if (!$place) return null;
		$selection = $this->moveSelection($place, $filter, $zone, null);
		return ['mailbox' => $place['id'], 'mailboxes' => [$place['id']], 'name' => $place['name'], 'shared' => $place['type'] === 'shared', 'source' => $place['source'], 'targets' => array_keys($place['targets']),
			'count' => $selection['count'], 'doubts' => count($selection['doubt']), 'upto' => $selection['upto'], 'digest' => $selection['digest'], 'left' => 0, 'token' => bin2hex(random_bytes(16))];
	}

	// The filter of a move: the candidates to check (view single) are moved as part of the list to tidy up.
	private static function moveFilter(array $filter): array
	{
		$filter += self::filter([]);
		if ($filter['view'] === 'single') $filter['view'] = 'tidy';
		return $filter;
	}

	/**
	 * The INBOX of every member mailbox in which this user may move, for a move of the list of all inboxes, in the order of
	 * their ids, and the number of messages of the list in the other member mailboxes, which a move leaves where they are.
	 * @return array{places: list<array>, left: int, members: list<int>}
	 */
	private function movePlaces(array $filter, DateTimeZone $zone): array
	{
		$members = array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id')->order('b.id')));
		$places = [];
		$left = 0;
		foreach ($members as $id) {
			$place = $this->movePlace($id, null, $filter);
			if ($place) $places[] = $place;
			else $left += (int)$this->db->fetchOne($this->scoped($id, null, $filter, $zone)->columns(['total' => new Zend_Db_Expr('COUNT(*)')]));
		}
		return ['places' => $places, 'left' => $left, 'members' => $members];
	}

	/**
	 * Move of the list of all inboxes: in each mailbox of movePlaces() its own selection like a move in that mailbox, all of
	 * them up to the same newest message ($upto, null: now). The digest binds the ordered mailboxes with their selections,
	 * so a mailbox joining or leaving (a permission given or withdrawn) changes it like a message; the targets are the roles
	 * every one of them has. None for more than MOVE_PLACES mailboxes and removed messages.
	 * @return array{places: list<array>, selections: array<int, array>, count: int, doubts: int, upto: int, digest: string, targets: list<string>, left: int, shared: bool}|null
	 */
	private function moveAll(array $filter, DateTimeZone $zone, ?int $upto): ?array
	{
		$filter += self::filter([]);
		if ($filter['removed']) return null;
		['places' => $places, 'left' => $left] = $this->movePlaces($filter, $zone);
		if (!$places || count($places) > self::MOVE_PLACES) return null;
		$selections = [];
		foreach ($places as $place) $selections[$place['id']] = $this->moveSelection($place, $filter, $zone, $upto);
		$upto ??= max(array_column($selections, 'upto'));
		$targets = array_keys($places[0]['targets']);
		foreach ($places as $place) $targets = array_values(array_intersect($targets, array_keys($place['targets'])));
		ksort($filter);
		$digest = hash('sha256', json_encode([$this->clientId, $this->userId, 'all', $filter, $zone->getName(), $upto,
			array_map(static fn(array $place) => [$place['id'], $place['source'], $selections[$place['id']]['count'], implode(',', $selections[$place['id']]['ids']), implode(',', $selections[$place['id']]['doubt'])], $places)], JSON_THROW_ON_ERROR));
		return ['places' => $places, 'selections' => $selections, 'count' => array_sum(array_column($selections, 'count')), 'doubts' => array_sum(array_map(static fn(array $selection) => count($selection['doubt']), $selections)),
			'upto' => $upto, 'digest' => $digest, 'targets' => $targets, 'left' => $left,
			'shared' => in_array('shared', array_column($places, 'type'), true)];
	}

	// The token of the job one move of all inboxes requests in a mailbox: a double click finds the same jobs.
	private static function placeToken(string $token, int $mailboxId): string
	{
		return substr(hash('sha256', $token . ':' . $mailboxId), 0, 32);
	}

	/**
	 * Requests the move of the list of all inboxes (moveStart() without a place): one job per mailbox under the locks of
	 * every member mailbox row, taken in the order of their ids. With all, exactly the messages moveAll() offered (the
	 * same digest) without the rows unticked and with the candidates to check added (moveAdded()); otherwise the ticked
	 * rows, each in the list of a mailbox the user may move in. The target is a role resolved per mailbox; a mailbox
	 * without it changes the list. A double click returns the jobs it created. @return array{job: int, mailbox: int, jobs: list<int>, mailboxes: list<int>}
	 */
	private function moveStartAll(array $filter, DateTimeZone $zone, array $request): array
	{
		if (!preg_match('/^[0-9a-f]{32}$/D', $request['token']) || !in_array($request['target'], Mail_Service_Move::TARGETS, true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if (!$request['all']) {
			if (!$request['picked']) throw new DomainException('MAIL_MOVE_NONE');
			if (array_diff($request['picked'], $request['shown'])) throw new DomainException('MAIL_MOVE_MIXED');
			if (count($request['picked']) > Mail_Service_Move::MAX) throw new DomainException('MAIL_MOVE_MAX');
		}
		$members = array_map('intval', $this->db->fetchCol($this->mailboxSelect()->reset(Zend_Db_Select::COLUMNS)->columns('b.id')->order('b.id')));
		if (!$members) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if (count($members) > self::MOVE_PLACES) throw new DomainException('MAIL_MOVE_MAX');
		$this->db->beginTransaction();
		try {
			// Every member mailbox row in ascending order: two requests over overlapping mailboxes wait for each other.
			foreach ($members as $id) $this->db->fetchOne('SELECT id FROM mailbox WHERE clientid = ? AND id = ? FOR UPDATE', [$this->clientId, $id]);
			$jobs = [];
			foreach ($members as $id) {
				$job = $this->db->fetchOne('SELECT id FROM mailmove WHERE clientid = ? AND userid = ? AND mailboxid = ? AND token = ?', [$this->clientId, $this->userId, $id, self::placeToken($request['token'], $id)]);
				if ($job !== false) $jobs[$id] = (int)$job;
			}
			if (!$jobs) {
				$ids = [];
				if ($request['all']) {
					$all = $this->moveAll($filter, $zone, $request['upto']);
					if (!$all || !hash_equals($all['digest'], $request['digest']) || !in_array($request['target'], $all['targets'], true)) throw new DomainException('MAIL_MOVE_CHANGED');
					if ($all['count'] > self::MOVE_IDS) throw new DomainException('MAIL_MOVE_MAX');
					$places = $all['places'];
					$drop = array_merge($request['except'] ?? [], array_diff($request['shown'], $request['picked']));
					$doubt = array_merge(...array_values(array_column($all['selections'], 'doubt')));
					$added = $this->moveAdded($request, $doubt);
					foreach ($places as $place) $ids[$place['id']] = array_values(array_unique(array_merge(array_diff($all['selections'][$place['id']]['ids'], $drop), array_intersect($added, $all['selections'][$place['id']]['doubt']))));
				} else {
					$places = $this->movePlaces($filter, $zone)['places'];
					foreach ($places as $place) $ids[$place['id']] = array_map('intval', $this->db->fetchCol($this->moveScope($place, $filter, $zone)->columns('m.id')->where('m.id IN (?)', $request['picked'])));
					if (array_sum(array_map('count', $ids)) !== count($request['picked'])) throw new DomainException('MAIL_MOVE_CHANGED');
				}
				$ids = array_filter($ids);
				if (!$ids) throw new DomainException('MAIL_MOVE_NONE');
				if (array_sum(array_map('count', $ids)) > Mail_Service_Move::MAX) throw new DomainException('MAIL_MOVE_MAX');
				foreach ($places as $place) {
					if (!isset($ids[$place['id']])) continue;
					$target = $place['targets'][$request['target']] ?? null;
					if (!$target) throw new DomainException('MAIL_MOVE_CHANGED');
					$jobs[$place['id']] = $this->moveJob($place['id'], $place['source'], $target, $ids[$place['id']], self::placeToken($request['token'], $place['id']), null);
				}
			}
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
		return ['job' => reset($jobs), 'mailbox' => array_key_first($jobs), 'jobs' => array_values($jobs), 'mailboxes' => array_keys($jobs)];
	}

	/**
	 * One click for a tidy group shown (start view and overview): per group whose mailbox this user may move in, exactly
	 * what the group's own list offers (moveOffer() with the group's filter), so a click moves only the messages of that group up
	 * to its newest one now; later arrivals stay, and a group that changed otherwise moves nothing. A group too large for
	 * one move is left to its list.
	 * @return array<string, array{mailbox: int, name: string, shared: bool, source: string, targets: list<string>, token: string, count: int, upto: int, digest: string, ids: list<int>}>
	 */
	public function groupMoves(?int $mailboxId, ?array $folder, array $groups, array $filter, DateTimeZone $zone): array
	{
		$moves = $places = [];
		foreach ($groups as $group) {
			$groupFilter = ['view' => 'tidy', 'group' => $group['id'], 'rank' => ''] + $filter;
			// The place of a group depends on its mailbox only: checked once per mailbox.
			$place = $places[(int)$group['mailboxid']] ??= $this->movePlace($mailboxId, $folder, $groupFilter) ?? false;
			if (!$place) continue;
			$selection = $this->moveSelection($place, $groupFilter, $zone, null);
			if ($selection['count'] > 0 && $selection['count'] <= Mail_Service_Move::MAX) $moves[$group['id']] = ['mailbox' => $place['id'], 'name' => $place['name'], 'shared' => $place['type'] === 'shared',
				'source' => $place['source'], 'targets' => array_keys($place['targets']), 'token' => bin2hex(random_bytes(16))] + $selection;
		}
		return $moves;
	}

	// The mailbox of a list for moving (a folder, one mailbox or one tidy group) when this user may move there; the folder
	// its messages are in and the targets other than that folder. Lists with messages no longer on the server have none.
	private function movePlace(?int $mailboxId, ?array $folder, array $filter): ?array
	{
		$filter += self::filter([]);
		if ($filter['removed']) return null;
		$id = $folder !== null ? (int)$folder['id'] : ($mailboxId ?? ($filter['group'] !== '' ? (int)strtok($filter['group'], '.') : null));
		if (!$id) return null;
		$mailbox = $this->db->fetchRow($this->mailboxSelect()->columns(['type'])->where('b.id = ?', $id));
		if (!$mailbox || !Mail_Service_Move::allowed($this->db, $this->clientId, $id, $this->userId)) return null;
		$source = $folder !== null ? (string)$folder['folder'] : Mail_Service_Folders::INBOX;
		$targets = array_filter(Mail_Service_Move::targets($this->db, $this->clientId, $id), static fn(array $target) => $target['name'] !== $source);
		return $targets ? ['id' => $id, 'name' => $mailbox['name'], 'type' => $mailbox['type'], 'source' => $source, 'targets' => $targets, 'folder' => $folder] : null;
	}

	// Messages of the list at the location of the place shown, still on the server.
	private function moveScope(array $place, array $filter, DateTimeZone $zone): Zend_Db_Select
	{
		return $this->scoped($place['folder'] === null ? $place['id'] : null, $place['folder'], $filter, $zone)
			->where('m.mailboxid = ?', $place['id'])->where('m.folder = ?', $place['source'])->where('m.serverremoved IS NULL AND m.serverdeleted IS NULL')->where('m.uid IS NOT NULL AND m.uidvalidity IS NOT NULL');
	}

	/**
	 * Messages of the list a move covers: at the location shown (the folder of the place, still on the server), up to the
	 * newest id $upto (null: now), newest first. The digest binds tenant, user, mailbox, folder, filter, $upto and the
	 * ordered ids themselves (up to MOVE_IDS, more can never be moved), so any message that left the list or joined it
	 * below $upto, also a swap that keeps number and sums, makes it differ. Of a list to tidy up, the candidates to check
	 * (tidyDoubt()) are kept apart (doubt, up to Mail_Service_Move::MAX), bound by the digest as a set of their own.
	 * @return array{count: int, upto: int, digest: string, ids: list<int>, doubt: list<int>}
	 */
	private function moveSelection(array $place, array $filter, DateTimeZone $zone, ?int $upto): array
	{
		$filter += self::filter([]);
		$select = $this->moveScope($place, $filter, $zone);
		if ($upto !== null) $select->where('m.id <= ?', $upto);
		$doubt = [];
		if ($filter['view'] === 'tidy') {
			$doubt = array_map('intval', $this->db->fetchCol((clone $select)->columns('m.id')->where($this->tidyDoubt() . ' IS NOT NULL')->order('m.id DESC')->limit(Mail_Service_Move::MAX)));
			$select->where($this->tidyDoubt() . ' IS NULL');
		}
		$ids = array_map('intval', $this->db->fetchCol((clone $select)->columns('m.id')->order('m.id DESC')->limit(self::MOVE_IDS + 1)));
		$count = count($ids) > self::MOVE_IDS ? (int)$this->db->fetchOne((clone $select)->columns(['total' => new Zend_Db_Expr('COUNT(*)')])) : count($ids);
		$upto ??= max($ids[0] ?? 0, $doubt[0] ?? 0);
		ksort($filter);
		$digest = hash('sha256', json_encode([$this->clientId, $this->userId, $place['id'], $place['source'], $filter, $zone->getName(), $upto, $count, implode(',', $ids), implode(',', $doubt)], JSON_THROW_ON_ERROR));
		return ['count' => $count, 'upto' => $upto, 'digest' => $digest, 'ids' => $ids, 'doubt' => $doubt];
	}

	/**
	 * The candidates to check a move of all adds (add, and those ticked on the page shown): each one of the set the server
	 * determined itself under the lock ($doubt), never twice; one that left it (moved, kept, held meanwhile) changes the list.
	 * @return list<int>
	 * @throws RuntimeException 404 (an id twice), DomainException MAIL_MOVE_CHANGED (not to check in this list)
	 */
	private function moveAdded(array $request, array $doubt): array
	{
		$add = $request['add'] ?? [];
		if (count($add) !== count(array_unique($add))) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if (array_diff($add, $doubt)) throw new DomainException('MAIL_MOVE_CHANGED');
		return array_values(array_unique(array_merge($add, array_intersect($request['picked'], $doubt))));
	}

	/**
	 * Requests a move of messages of the list as shown (Mail_Service_Move): with all, every message over all pages up to
	 * $upto when the digest still matches, except those unticked on the page shown and those the page names as unticked on
	 * other pages of the same selection (except: only taken away from the set the server determined), and with the candidates
	 * to check that are ticked (moveAdded()); otherwise the ticked messages, each still in the list at the location shown. Rights and selection are checked under the lock of the mailbox row: a
	 * double click (the same token) returns the job it created, and two users never request more than was shown.
	 * @param array{target: string, token: string, all: bool, upto: int, digest: string, shown: list<int>, picked: list<int>, except?: list<int>, add?: list<int>} $request
	 * @return array{job: int, mailbox: int}
	 * @throws DomainException MAIL_MOVE_NONE (nothing selected), MAIL_MOVE_CHANGED (the list changed), MAIL_MOVE_MAX (too many),
	 *         MAIL_MOVE_MIXED (ticked rows the page did not offer for moving)
	 * @throws RuntimeException 404 (no member, no such target), 403 (no move permission)
	 */
	public function moveStart(?int $mailboxId, ?array $folder, array $filter, DateTimeZone $zone, array $request): array
	{
		$filter = self::moveFilter($filter);
		if ($mailboxId === null && $folder === null && $filter['group'] === '') return $this->moveStartAll($filter, $zone, $request);
		$id = $folder !== null ? (int)$folder['id'] : ($mailboxId ?? ($filter['group'] !== '' ? (int)strtok($filter['group'], '.') : null));
		if (!$id || !preg_match('/^[0-9a-f]{32}$/D', $request['token'])) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $this->moveLocked($id, $request['token'], function () use ($id, $mailboxId, $folder, $filter, $zone, $request): int {
			$place = $this->movePlace($mailboxId, $folder, $filter);
			if (!$place) throw new RuntimeException('MAIL_DENIED', 403);
			$target = $place['targets'][$request['target']] ?? null;
			if (!$target) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if ($request['all']) {
				// Exactly the messages the list had, checked as the ordered set, without the rows unticked on the page shown.
				$selection = $this->moveSelection($place, $filter, $zone, $request['upto']);
				if (!hash_equals($selection['digest'], $request['digest'])) throw new DomainException('MAIL_MOVE_CHANGED');
				$ids = array_values(array_unique(array_merge(array_diff($selection['ids'], $request['except'] ?? [], array_diff($request['shown'], $request['picked'])), $this->moveAdded($request, $selection['doubt']))));
				if ($selection['count'] > self::MOVE_IDS) throw new DomainException('MAIL_MOVE_MAX');
			} else {
				if (!$request['picked']) throw new DomainException('MAIL_MOVE_NONE');
				// Rows the page did not offer for moving (ticked for the AI check only): no safe selection, nothing is moved.
				if (array_diff($request['picked'], $request['shown'])) throw new DomainException('MAIL_MOVE_MIXED');
				$ids = array_map('intval', $this->db->fetchCol($this->moveScope($place, $filter, $zone)->columns('m.id')->where('m.id IN (?)', $request['picked'])));
				if (count($ids) !== count($request['picked'])) throw new DomainException('MAIL_MOVE_CHANGED');
			}
			if (!$ids) throw new DomainException('MAIL_MOVE_NONE');
			if (count($ids) > Mail_Service_Move::MAX) throw new DomainException('MAIL_MOVE_MAX');
			return $this->moveJob($id, $place['source'], $target, $ids, $request['token'], null);
		});
	}

	// The location of a message on the mail server as a page showed it (folder, UIDVALIDITY, UID); a move compares it.
	public static function at(array $message): string
	{
		return substr(hash('sha256', $message['folder'] . "\0" . $message['uidvalidity'] . "\0" . $message['uid']), 0, 32);
	}

	/**
	 * Targets for moving single rows of a list (also of all inboxes), per mailbox of the rows in which this user may move
	 * (Mail_Service_Move::allowed()): role => folder name, and whether the mailbox is shared. Per mailbox, not per row.
	 * @return array<int, array{targets: array<string, string>, shared: bool}>
	 */
	public function rowMoves(array $rows): array
	{
		$moves = [];
		foreach ($rows as $row) {
			$id = (int)$row['mailboxid'];
			if (array_key_exists($id, $moves)) continue;
			$targets = Mail_Service_Move::allowed($this->db, $this->clientId, $id, $this->userId) ? Mail_Service_Move::targets($this->db, $this->clientId, $id) : [];
			$moves[$id] = $targets ? ['targets' => array_map(static fn(array $target) => (string)$target['name'], $targets), 'shared' => $row['mailboxtype'] === 'shared'] : null;
		}
		return array_filter($moves);
	}

	/**
	 * Requests a move of one message the user can see, from the folder it is in on the server to the target role. With
	 * $at (self::at() of the page), only from the location the page showed: a message moved elsewhere meanwhile stays.
	 * @return array{job: int, mailbox: int}
	 * @throws DomainException MAIL_MOVE_NONE when the message is not on the server, MAIL_MOVE_CHANGED when it is no longer
	 *         where the page showed it; RuntimeException 404, 403
	 */
	public function moveMessage(int $id, string $role, string $token, ?string $at = null): array
	{
		$message = $this->message($id);
		if (!preg_match('/^[0-9a-f]{32}$/D', $token)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$mailboxId = (int)$message['mailboxid'];
		return $this->moveLocked($mailboxId, $token, function () use ($id, $role, $token, $mailboxId, $at): int {
			if (!Mail_Service_Move::allowed($this->db, $this->clientId, $mailboxId, $this->userId)) throw new RuntimeException('MAIL_DENIED', 403);
			$message = $this->db->fetchRow('SELECT folder, uid, uidvalidity, serverremoved, serverdeleted FROM mailmessage WHERE clientid = ? AND id = ?', [$this->clientId, $id]);
			if ($message['folder'] === null || $message['uid'] === null || $message['uidvalidity'] === null || $message['serverremoved'] !== null) throw new DomainException('MAIL_MOVE_NONE');
			// Marked for deletion by another program: a move would carry the mark along, so the message stays where it is.
			if ($message['serverdeleted'] !== null) throw new DomainException('MAIL_MOVE_DELETED');
			if ($at !== null && !hash_equals(self::at($message), $at)) throw new DomainException('MAIL_MOVE_CHANGED');
			$target = Mail_Service_Move::targets($this->db, $this->clientId, $mailboxId)[$role] ?? null;
			if (!$target || $target['name'] === $message['folder']) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			return $this->moveJob($mailboxId, (string)$message['folder'], $target, [$id], $token, null);
		});
	}

	/**
	 * Moves the messages of an executed move of this user back to the folder they came from, where they still are at the
	 * location the move gave them. A move back is never moved back again from here.
	 * @return array{job: int, mailbox: int}
	 * @throws DomainException MAIL_MOVE_NONE when none is left at that location; RuntimeException 404, 403
	 */
	public function moveBack(int $jobId, string $token): array
	{
		$job = $this->db->fetchRow('SELECT * FROM mailmove WHERE id = ? AND clientid = ? AND userid = ? AND restoreof IS NULL', [$jobId, $this->clientId, $this->userId]);
		if (!$job || !$this->member((int)$job['mailboxid']) || !preg_match('/^[0-9a-f]{32}$/D', $token)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$mailboxId = (int)$job['mailboxid'];
		return $this->moveLocked($mailboxId, $token, function () use ($job, $token, $mailboxId): int {
			if (!Mail_Service_Move::allowed($this->db, $this->clientId, $mailboxId, $this->userId)) throw new RuntimeException('MAIL_DENIED', 403);
			$folder = $this->db->fetchRow('SELECT name, role FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND name = ? AND selectable = 1 AND serverremoved IS NULL', [$this->clientId, $mailboxId, $job['folder']]);
			if (!$folder) throw new DomainException('MAIL_MOVE_NONE');
			$ids = array_map('intval', $this->db->fetchCol($this->moveLeftSelect(), [(int)$job['id'], $job['target']]));
			if (!$ids) throw new DomainException('MAIL_MOVE_NONE');
			$role = $folder['name'] === Mail_Service_Folders::INBOX ? 'inbox' : (string)($folder['role'] ?? 'folder');
			return $this->moveJob($mailboxId, (string)$job['target'], ['name' => $folder['name'], 'role' => $role], $ids, $token, (int)$job['id']);
		});
	}

	// Messages of an executed move still at the location the move gave them, which a move back covers.
	private function moveLeftSelect(): string
	{
		return "SELECT i.mailmessageid FROM mailmoveitem i JOIN mailmessage m ON m.clientid = i.clientid AND m.id = i.mailmessageid WHERE i.moveid = ? AND i.state = 'moved'"
			. ' AND m.folder = ? AND m.uidvalidity = i.targetvalidity AND m.uid = i.targetuid AND m.serverremoved IS NULL AND m.serverdeleted IS NULL';
	}

	private function moveLeft(array $job): bool
	{
		return (bool)$this->db->fetchOne($this->moveLeftSelect() . ' LIMIT 1', [(int)$job['id'], $job['target']]);
	}

	// Runs a move request under the lock of the mailbox row; a request with a token already used returns its job.
	private function moveLocked(int $mailboxId, string $token, callable $create): array
	{
		$this->db->beginTransaction();
		try {
			$this->db->fetchOne('SELECT id FROM mailbox WHERE clientid = ? AND id = ? FOR UPDATE', [$this->clientId, $mailboxId]);
			$job = $this->db->fetchRow('SELECT id, mailboxid FROM mailmove WHERE clientid = ? AND userid = ? AND token = ?', [$this->clientId, $this->userId, $token]);
			if ($job && (int)$job['mailboxid'] !== $mailboxId) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if (!$job && !$this->member($mailboxId)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$id = $job ? (int)$job['id'] : $create();
			$this->db->commit();
			return ['job' => $id, 'mailbox' => $mailboxId];
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	// A job with the messages at their current server location in the source folder.
	private function moveJob(int $mailboxId, string $source, array $target, array $ids, string $token, ?int $restore): int
	{
		$now = gmdate('Y-m-d H:i:s');
		$this->db->insert('mailmove', ['clientid' => $this->clientId, 'mailboxid' => $mailboxId, 'userid' => $this->userId, 'token' => $token, 'folder' => $source, 'target' => $target['name'],
			'targetrole' => $target['role'], 'restoreof' => $restore, 'state' => 'queued', 'created' => $now]);
		$job = (int)$this->db->lastInsertId();
		$total = 0;
		foreach (array_chunk($ids, 1000) as $batch) {
			$total += $this->db->query("INSERT INTO mailmoveitem (moveid, clientid, mailmessageid, uidvalidity, uid, state) SELECT ?, clientid, id, uidvalidity, uid, 'pending' FROM mailmessage"
				. ' WHERE clientid = ? AND mailboxid = ? AND folder = ? AND serverremoved IS NULL AND serverdeleted IS NULL AND uid IS NOT NULL AND uidvalidity IS NOT NULL AND id IN (' . implode(',', array_map('intval', $batch)) . ')',
				[$job, $this->clientId, $mailboxId, $source])->rowCount();
		}
		if (!$total) throw new DomainException('MAIL_MOVE_NONE');
		$this->db->update('mailmove', ['total' => $total], ['id = ?' => $job]);
		return $job;
	}

	/** Executes the waiting moves of a mailbox now when no retrieval holds it (Mail_Service_Move::now()). */
	public function moveNow(int $mailboxId): bool
	{
		return Mail_Service_Move::now($this->db, $this->clientId, $mailboxId);
	}

	/**
	 * Outcome of a move of this user: target folder, moved, left (with the reasons), unclear and whether it still waits
	 * (for a retrieval holding the mailbox, or for the comparison of messages whose command got no answer); whether it can
	 * be moved back (an executed move, not a move back, while the user may still move there). null for other moves.
	 * @return array{id: int, mailbox: string, target: array, restore: bool, state: string, total: int, moved: int, remaining: array<string, int>, unclear: int, waiting: int, back: bool}|null
	 */
	public function moveResult(int $jobId): ?array
	{
		$job = $this->db->fetchRow('SELECT j.*, b.name AS mailbox FROM mailmove j JOIN mailbox b ON b.clientid = j.clientid AND b.id = j.mailboxid WHERE j.id = ? AND j.clientid = ? AND j.userid = ?',
			[$jobId, $this->clientId, $this->userId]);
		if (!$job) return null;
		Mail_Service_Move::expire($this->db, $this->clientId, (int)$job['mailboxid']);
		$items = $this->db->fetchAll('SELECT state, reason, COUNT(*) AS total FROM mailmoveitem WHERE moveid = ? GROUP BY state, reason', [$jobId]);
		$count = static fn(array $states) => array_sum(array_map(static fn($row) => in_array($row['state'], $states, true) ? (int)$row['total'] : 0, $items));
		$remaining = [];
		foreach ($items as $row) if ($row['state'] === 'remaining') $remaining[(string)$row['reason']] = (int)$row['total'];
		$folder = $this->db->fetchRow('SELECT name, role, specialuse, pathdelimiter FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND name = ?', [$this->clientId, (int)$job['mailboxid'], $job['target']])
			?: ['name' => $job['target'], 'role' => null, 'specialuse' => 0, 'pathdelimiter' => null];
		$moved = $count(['moved']);
		$state = $this->db->fetchOne('SELECT state FROM mailmove WHERE id = ?', [$jobId]);
		return ['id' => (int)$job['id'], 'mailbox' => $job['mailbox'], 'target' => $folder, 'restore' => $job['restoreof'] !== null, 'state' => $state, 'total' => (int)$job['total'], 'moved' => $moved,
			'remaining' => $remaining, 'unclear' => $count(['unclear']), 'waiting' => $count(['pending', 'sent']),
			'back' => $moved > 0 && $job['restoreof'] === null && $state === 'done' && $this->moveLeft($job) && Mail_Service_Move::allowed($this->db, $this->clientId, (int)$job['mailboxid'], $this->userId),
			'token' => bin2hex(random_bytes(16))];
	}

	/**
	 * Outcome of the jobs of one move of all inboxes (moveResult() each, only this user's): the numbers summed, the target
	 * of the first, and the ids and tokens of all of them for their move back. null when none is this user's.
	 */
	public function moveResults(array $jobIds): ?array
	{
		$results = array_values(array_filter(array_map(fn(int $id) => $this->moveResult($id), $jobIds)));
		if (count($results) < 2) return $results[0] ?? null;
		$remaining = [];
		foreach ($results as $result) foreach ($result['remaining'] as $reason => $number) $remaining[$reason] = ($remaining[$reason] ?? 0) + $number;
		$sum = static fn(string $key) => array_sum(array_column($results, $key));
		$back = array_values(array_filter($results, static fn(array $result) => $result['back']));
		return ['id' => implode(',', array_column($results, 'id')), 'mailbox' => implode(', ', array_column($results, 'mailbox')), 'target' => $results[0]['target'], 'restore' => $results[0]['restore'],
			'state' => array_diff(array_column($results, 'state'), ['done']) ? 'queued' : 'done', 'total' => $sum('total'), 'moved' => $sum('moved'), 'remaining' => $remaining, 'unclear' => $sum('unclear'),
			'waiting' => $sum('waiting'), 'back' => (bool)$back, 'backid' => implode(',', array_column($back, 'id')), 'token' => implode(',', array_column($back, 'token'))];
	}

	/**
	 * Moves the jobs of one move of all inboxes back (moveBack() each, with its own token): jobs that are not this user's
	 * or have nothing left to move back are passed over. @return array{jobs: list<int>, mailboxes: list<int>, skipped: int}
	 * @throws DomainException MAIL_MOVE_NONE when none could be moved back
	 */
	public function moveBackAll(array $jobIds, array $tokens): array
	{
		$jobs = $mailboxes = [];
		foreach (array_combine($jobIds, $tokens) as $id => $token) {
			try {
				$job = $this->moveBack((int)$id, (string)$token);
				$jobs[] = $job['job'];
				$mailboxes[] = $job['mailbox'];
			} catch (DomainException | RuntimeException $exception) {
				if (!in_array($exception->getMessage(), ['MAIL_MOVE_NONE', 'MAIL_NOT_FOUND', 'MAIL_DENIED'], true)) throw $exception;
			}
		}
		if (!$jobs) throw new DomainException('MAIL_MOVE_NONE');
		return ['jobs' => $jobs, 'mailboxes' => $mailboxes, 'skipped' => count($jobIds) - count($jobs)];
	}

	/**
	 * Target roles for moving one message this user can see: none without the move permission or when the message is not
	 * on the mail server; with a token for the request.
	 * @return array{targets: list<string>, token: string}
	 */
	public function moveTargets(array $message): array
	{
		$mailboxId = (int)$message['mailboxid'];
		$movable = $message['folder'] !== null && $message['uid'] !== null && $message['serverremoved'] === null && $message['serverdeleted'] === null && Mail_Service_Move::allowed($this->db, $this->clientId, $mailboxId, $this->userId);
		$targets = $movable ? array_keys(array_filter(Mail_Service_Move::targets($this->db, $this->clientId, $mailboxId), static fn(array $target) => $target['name'] !== $message['folder'])) : [];
		return ['targets' => $targets, 'token' => bin2hex(random_bytes(16))];
	}
}
