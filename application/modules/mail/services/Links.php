<?php

// Confirmed assignments of stored messages to contacts and ERP objects (mailmessagelink). A link belongs to the message
// and grants no access: reading needs the message (Mail_Model_Inbox rules: membership, released folders, personal
// mailboxes for their owner only) and, per target, the view permission of its module and the tenant that currently owns
// that module's data. Targets that are deleted, foreign or no longer permitted are hidden, never remapped. Changing needs
// the edit right on the message: the owner of a personal mailbox, or in a shared mailbox a member with canwork while no
// active colleague is responsible for the request. Target types are a fixed list: no class or table name comes from
// input. Writes run on the application connection, so a contact created from a message commits together with its link;
// processing state, responsibility, read states and server queues stay untouched.
class Mail_Service_Links
{
	// type => module, controller, table, number column (null: the internal ID is the visible number), date column (null: none)
	public const TYPES = [
		'contact' => ['contacts', 'contact', 'contact', 'contactid', null],
		'contactperson' => ['contacts', 'contactperson', 'contactperson', null, null],
		'inquiry' => ['contacts', 'inquiry', 'shopinquirydata', null, 'created'],
		'quoterequest' => ['purchases', 'quoterequest', 'quoterequest', 'quoterequestid', 'quoterequestdate'],
		'purchaseorder' => ['purchases', 'purchaseorder', 'purchaseorder', 'purchaseorderid', 'purchaseorderdate'],
		'quote' => ['sales', 'quote', 'quote', 'quoteid', 'quotedate'],
		'salesorder' => ['sales', 'salesorder', 'salesorder', 'salesorderid', 'salesorderdate'],
		'invoice' => ['sales', 'invoice', 'invoice', 'invoiceid', 'invoicedate'],
		'process' => ['processes', 'process', 'process', null, 'processdate'],
		'task' => ['tasks', 'task', 'task', null, 'taskdate'],
	];
	public const DOCUMENTS = ['inquiry', 'quoterequest', 'purchaseorder', 'quote', 'salesorder', 'invoice', 'process', 'task'];
	// Types with the free reference field (customer order or project reference), searched besides number, name and title.
	private const REFERENCES = ['quoterequest', 'purchaseorder', 'quote', 'salesorder', 'invoice', 'process'];
	// Subject words naming a document type, German and English; a number follows (with "Nr.", "No.", "#" or ":").
	private const HINTS = [
		'angebotsanfrage|preisanfrage|request for quotation|rfq' => ['quoterequest'],
		'anfrage|inquiry|enquiry' => ['inquiry', 'quoterequest'],
		'angebot|quotation|quote|offer' => ['quote'],
		'auftragsbestätigung|auftrag|order confirmation|sales order' => ['salesorder'],
		'bestellung|purchase order|po|order' => ['purchaseorder', 'salesorder'],
		'rechnung|invoice' => ['invoice'],
		'vorgang|projekt|process|project' => ['process'],
		'aufgabe|task' => ['task'],
		'kundennummer|kunden-nr|kundennr|lieferantennummer|customer number|customer no|supplier number|supplier no|kontakt' => ['contact'],
	];
	public const ROLES = ['customer', 'supplier', 'prospect'];
	public const MAX_CHANGES = 10;
	// Objects counted by one grouped read of mattersFor().
	public const MATTERS_FOR = 50;
	private const SEARCH_LIMIT = 10;
	private const HINT_LIMIT = 5;
	// Sales documents a DEEC reference "document number/customer number" may name, and the text searched for it.
	public const REFERENCE_TYPES = ['quote', 'salesorder', 'invoice'];
	private const REFERENCE_LIMIT = 3;
	private const REFERENCE_TEXT = 20000;

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;
	private DEEC_Permission $permission;
	private array $owners = [];

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$context = DEEC_Mail_Access::context();
		if (!$context) throw new RuntimeException('MAIL_DENIED', 403);
		[$this->clientId, $this->userId] = $context;
		$this->db = $db ?? Zend_Db_Table::getDefaultAdapter();
		$this->permission = new DEEC_Permission(Zend_Registry::get('User'));
	}

	/**
	 * The tenant that currently owns the data of a target type, as the ERP modules resolve it; 0 when there is none. A
	 * module without an owner of its own (tasks) belongs to the selected tenant, also where the request runs in a module
	 * whose data the parent owns (the history of a contact).
	 */
	public function owner(string $type): int
	{
		if (isset($this->owners[$type])) return $this->owners[$type];
		$client = Zend_Registry::get('Client');
		$selected = (int)($client['selected'] ?? $client['id']);
		$module = $type === 'inquiry' ? 'shops' : self::TYPES[$type][0];
		$owner = !empty($client['parentid']) ? (int)($client['modules'][$module] ?? ($type === 'inquiry' ? 0 : $selected)) : $selected;
		return $this->owners[$type] = $owner;
	}

	// Module and permission area of a target type as the ACL resolves its route: contacts/inquiry and contact persons are
	// covered by contacts/contact, so a regular user needs no extra entry.
	private function area(string $type): array
	{
		[$module, $controller] = self::TYPES[$type];
		return [$module, $this->permission->resolveController(new Zend_Controller_Request_Simple('view', $controller, $module))];
	}

	/** View permission of a target type; modules without their own permission entry keep the ACL default, as the ERP history does. */
	public function allowed(string $type): bool
	{
		[$module, $area] = $this->area($type);
		return $this->owner($type) > 0 && (!$this->permission->hasModule($module) || $this->permission->hasActionPermission($module, $area, 'view'));
	}

	/** Action that opens a target for this user: its edit page with the edit permission, otherwise its read view. */
	public function action(string $type): string
	{
		[$module, $area] = $this->area($type);
		return !$this->permission->hasModule($module) || $this->permission->hasActionPermission($module, $area, 'edit') ? 'edit' : 'view';
	}

	/**
	 * The way back of a message opened from the history of an ERP object (contacts/email): origin, the object (type:id),
	 * and back, the token of that history page that restores its filter there. Only well-formed values; back only with an origin.
	 * @return array{origin: ?string, back: ?string}
	 */
	public static function way(array $values): array
	{
		$origin = is_string($values['origin'] ?? null) && preg_match('/^([a-z]+):[1-9][0-9]{0,9}$/D', $values['origin'], $parts) && isset(self::TYPES[$parts[1]]) ? $values['origin'] : null;
		return ['origin' => $origin, 'back' => $origin !== null && is_string($values['back'] ?? null) && preg_match('/^[a-f0-9]{16}$/D', $values['back']) ? $values['back'] : null];
	}

	/** The object of an origin (way()) as the user may open it now, or null. */
	public function origin(string $origin): ?array
	{
		[$type, $id] = explode(':', $origin);
		return $this->targets([[$type, $this->owner($type), (int)$id]])[$origin] ?? null;
	}

	/** Visible messages of the user, as SQL condition on m (mailmessage), b (mailbox) and mu (mailboxuser of this user). */
	public static function visible(): string
	{
		return "(b.type = 'shared' OR b.owneruserid = mu.userid) AND (b.type = 'personal' OR m.folder IS NULL OR m.folder = 'INBOX'"
			. ' OR EXISTS (SELECT 1 FROM mailfolder vf WHERE vf.clientid = m.clientid AND vf.mailboxid = m.mailboxid AND vf.name = m.folder AND vf.syncenabled = 1))';
	}

	// The user may change the assignments: owner of a personal mailbox, or an active member with the edit permission of a
	// shared one while no active colleague with the edit permission is responsible for the request.
	private function writable(): string
	{
		$colleague = 'EXISTS (SELECT 1 FROM mailboxuser e JOIN user eu ON eu.id = e.userid AND eu.clientid = e.clientid AND eu.activated = 1 AND eu.deleted = 0'
			. ' WHERE e.clientid = m.clientid AND e.mailboxid = m.mailboxid AND e.userid = m.workuserid AND e.canwork = 1)';
		return "((b.type = 'personal' AND b.owneruserid = mu.userid) OR (b.type = 'shared' AND mu.canwork = 1"
			. ' AND EXISTS (SELECT 1 FROM user au WHERE au.id = mu.userid AND au.clientid = mu.clientid AND au.activated = 1 AND au.deleted = 0)'
			. " AND NOT (m.workstate = 'progress' AND m.workuserid <> mu.userid AND $colleague)))";
	}

	/**
	 * Access of this user to a message, without its content: whether it is visible and whether its assignments may be
	 * changed. With $lock the row is locked until the end of the transaction, so changes of one message run one at a time.
	 * @throws RuntimeException 404 when the message is not visible
	 */
	public function access(int $id, bool $lock = false): array
	{
		$row = $this->db->fetchRow('SELECT m.id, m.mailboxid, b.type, m.workstate, m.workuserid, ' . $this->writable() . ' AS canlink FROM mailmessage m'
			. ' JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid JOIN mailboxuser mu ON mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid AND mu.userid = ?'
			. ' WHERE m.clientid = ? AND m.id = ? AND b.deleted = 0 AND ' . self::visible() . ($lock ? ' FOR UPDATE' : ''), [$this->userId, $this->clientId, $id]);
		if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$row['canlink'] = (bool)(int)$row['canlink'];
		return $row;
	}

	/** Stored links of messages (raw rows, no target check), grouped by message ID. */
	private function stored(array $messageIds): array
	{
		$links = [];
		if (!$messageIds) return $links;
		foreach ($this->db->fetchAll('SELECT mailmessageid, targettype, targetclientid, targetid FROM mailmessagelink WHERE clientid = ? AND mailmessageid IN (' . implode(',', array_map('intval', $messageIds)) . ')'
			. ' ORDER BY id', [$this->clientId]) as $row) $links[(int)$row['mailmessageid']][] = $row;
		return $links;
	}

	/** Version of the assignments of a message the user saw; any change of the links changes it. */
	private static function state(array $stored): string
	{
		$keys = array_map(fn(array $row) => $row['targettype'] . ':' . (int)$row['targetclientid'] . ':' . (int)$row['targetid'], $stored);
		sort($keys);
		return substr(hash('sha256', implode(',', $keys)), 0, 16);
	}

	/**
	 * Assignments of a message the user may read: the visible targets with their current details, the version for the
	 * next change and whether this user may change them.
	 */
	public function links(int $id): array
	{
		$access = $this->access($id);
		$stored = $this->stored([$id])[$id] ?? [];
		$targets = $this->targets(array_map(fn(array $row) => [$row['targettype'], (int)$row['targetclientid'], (int)$row['targetid']], $stored));
		return ['targets' => array_values($targets), 'state' => self::state($stored), 'canlink' => $access['canlink'], 'hidden' => count($stored) - count($targets)];
	}

	/**
	 * A number to call back for listed messages, by id: the first stored phone or mobile number (never a fax) of the one
	 * contact the message is assigned to for the current owner of contacts (directly or through a contact person), else of
	 * the one contact the sender's exact address belongs to, also as a contact person's. Only with the view permission of
	 * contacts; none where no single contact or no callable number is known. Nothing is taken from the message's text; a
	 * trunk zero written as "(0)" after the country code is not dialled. @return array<int, array{number: string, dial: string}>
	 */
	public function phones(array $rows): array
	{
		if (!$rows || !$this->allowed('contact')) return [];
		$owner = $this->owner('contact');
		$stored = $this->stored(array_map(static fn(array $row) => (int)$row['id'], $rows));
		$keys = [];
		foreach ($stored as $links) foreach ($links as $link) if (in_array($link['targettype'], ['contact', 'contactperson'], true)) $keys[] = [$link['targettype'], (int)$link['targetclientid'], (int)$link['targetid']];
		$targets = $this->targets($keys);
		$contacts = $addresses = [];
		foreach ($rows as $row) {
			$id = (int)$row['id'];
			$linked = [];
			// Only a link stored for the current owner of its type: one from an earlier owner stays hidden (links()), it never
			// stands for the contact of the same id now.
			foreach ($stored[$id] ?? [] as $link) if ((int)$link['targetclientid'] === $this->owner($link['targettype']) && ($contact = $targets[$link['targettype'] . ':' . (int)$link['targetid']]['contact'] ?? null))
				$linked[$contact] = $contact;
			if ($linked) {
				if (count($linked) === 1) $contacts[$id] = reset($linked);
			} elseif (($address = trim((string)$row['fromaddress'])) !== '') $addresses[$id] = $address;
		}
		// Every contact an address belongs to, directly or as a contact person's, without a limit: only exactly one counts.
		$found = [];
		if ($addresses) foreach ($this->db->fetchAll("SELECT DISTINCT e.email, c.id FROM email e LEFT JOIN contactperson p ON e.controller = 'contactperson' AND p.clientid = e.clientid AND p.id = e.parentid"
			. " AND p.deleted = 0 AND p.module = 'contacts' AND p.controller = 'contact' JOIN contact c ON c.clientid = e.clientid AND c.id = IF(e.controller = 'contact', e.parentid, p.parentid) AND c.deleted = 0"
			. " WHERE e.clientid = ? AND e.deleted = 0 AND e.module = 'contacts' AND e.controller IN ('contact', 'contactperson') AND " . $this->db->quoteInto('e.email IN (?)', array_values(array_unique($addresses))), [$owner]) as $match)
			$found[mb_strtolower($match['email'])][(int)$match['id']] = (int)$match['id'];
		foreach ($addresses as $id => $address) if (count($found[mb_strtolower($address)] ?? []) === 1) $contacts[$id] = reset($found[mb_strtolower($address)]);
		if (!$contacts) return [];
		$numbers = [];
		foreach ($this->db->fetchAll("SELECT parentid, phone FROM phone WHERE clientid = ? AND module = 'contacts' AND controller = 'contact' AND deleted = 0 AND type IN ('phone', 'mobile')"
			. ' AND parentid IN (' . implode(',', array_unique($contacts)) . ") ORDER BY parentid, type = 'phone' DESC, ordering, id", [$owner]) as $phone) {
			$number = trim((string)$phone['phone']);
			$dial = preg_replace('/[^0-9+]/', '', str_replace('(0)', '', $number));
			if (!isset($numbers[(int)$phone['parentid']]) && preg_match('/^\+?[0-9]{5,20}$/', $dial)) $numbers[(int)$phone['parentid']] = ['number' => $number, 'dial' => $dial];
		}
		$phones = [];
		foreach ($contacts as $id => $contact) if (isset($numbers[$contact])) $phones[$id] = $numbers[$contact];
		return $phones;
	}

	/**
	 * Current details of targets the user may see, keyed "type:id"; deleted, foreign and not permitted ones are left out.
	 * One query per target type.
	 * @param array<array{0: string, 1: int, 2: int}> $keys type, tenant stored with the link, internal ID
	 */
	public function targets(array $keys): array
	{
		$ids = [];
		foreach ($keys as [$type, $client, $id]) {
			if (isset(self::TYPES[$type]) && $client === $this->owner($type) && $id > 0) $ids[$type][$id] = $id;
		}
		$result = [];
		foreach ($ids as $type => $list) {
			if (!$this->allowed($type)) continue;
			foreach ($this->fetch($type, $this->db->quoteInto('t.id IN (?)', array_values($list))) as $row) $result[$type . ':' . $row['id']] = $row;
		}
		return $result;
	}

	// Display rows of one target type for a condition on t, with $first (an SQL condition) ordered first; the partner
	// contact is resolved within the contact tenant.
	private function fetch(string $type, string $where, int $limit = 0, ?string $first = null): array
	{
		[$module, $controller, $table, $number, $date] = self::TYPES[$type];
		$owner = $this->owner($type);
		$contacts = $this->owner('contact');
		$select = $this->db->select()->from(['t' => $table], ['id', 'date' => $date !== null ? 't.' . $date : new Zend_Db_Expr('NULL')])->where('t.clientid = ?', $owner)->where('t.deleted = 0')->where($where);
		if ($type === 'contact') {
			$select->columns(['number' => 't.contactid', 'name' => new Zend_Db_Expr("TRIM(CONCAT_WS(' ', t.name1, t.name2))"), 'detail' => new Zend_Db_Expr('NULL'), 'contact' => 't.id',
				'place' => new Zend_Db_Expr("(SELECT TRIM(CONCAT_WS(' ', a.street, a.postcode, a.city)) FROM address a WHERE a.parentid = t.id AND a.clientid = t.clientid AND a.module = 'contacts' AND a.controller = 'contact' AND a.deleted = 0 ORDER BY a.type = 'billing' DESC, a.id LIMIT 1)")]);
		} elseif ($type === 'contactperson') {
			$select->join(['c' => 'contact'], "c.id = t.parentid AND c.clientid = t.clientid AND c.deleted = 0 AND t.module = 'contacts' AND t.controller = 'contact'", [])
				->columns(['number' => new Zend_Db_Expr('NULL'), 'name' => new Zend_Db_Expr("TRIM(CONCAT_WS(' ', c.name1, c.name2))"), 'detail' => new Zend_Db_Expr("TRIM(CONCAT_WS(' ', t.firstname, t.lastname))"), 'contact' => 'c.id', 'place' => new Zend_Db_Expr('NULL')]);
		} else {
			// Shop inquiries store the internal contact ID, documents the contact number.
			$join = $type === 'inquiry' ? 'c.id = t.contactid' : 'c.contactid = t.contactid AND t.contactid > 0';
			$select->joinLeft(['c' => 'contact'], $join . $this->db->quoteInto(' AND c.clientid = ? AND c.deleted = 0', $contacts), [])
				->columns(['number' => $number !== null ? 't.' . $number : 't.id', 'contact' => 'c.id', 'place' => new Zend_Db_Expr('NULL'),
					'name' => $type === 'inquiry' ? new Zend_Db_Expr("TRIM(CONCAT_WS(' ', c.name1, c.name2))") : new Zend_Db_Expr("COALESCE(NULLIF(TRIM(t.billingname1), ''), TRIM(CONCAT_WS(' ', c.name1, c.name2)))"),
					'detail' => $type === 'inquiry' ? 't.status' : new Zend_Db_Expr($type === 'process' || $type === 'task' ? 't.title' : "COALESCE(NULLIF(t.title, ''), t.subject)")]);
		}
		$select->columns(['reference' => in_array($type, self::REFERENCES, true) ? new Zend_Db_Expr("NULLIF(TRIM(t.reference), '')") : new Zend_Db_Expr('NULL')]);
		$document = DEEC_Permission::isDocument($module, $controller);
		if ($document) $select->columns(['state' => 't.state', 'completed' => 't.completed', 'cancelled' => 't.cancelled']);
		if ($limit > 0) $select->order(array_merge($first !== null ? [new Zend_Db_Expr('(' . $first . ') DESC')] : [], ['t.id DESC']))->limit($limit);
		$rows = $this->db->fetchAll($select);
		$action = $this->action($type);
		foreach ($rows as &$row) {
			$row['id'] = (int)$row['id'];
			$row['contact'] = $row['contact'] !== null ? (int)$row['contact'] : null;
			// Issued documents open read-only; linking them there directly keeps the query that a redirect would drop.
			$open = $action;
			if ($document) {
				if ($action === 'edit' && DEEC_Permission::isDocumentReadonly($module, $controller, [$controller . 'id' => $row['number']] + $row)) $open = 'view';
				unset($row['state'], $row['completed'], $row['cancelled']);
			}
			// A contact person is opened on its contact's page.
			$row += ['type' => $type, 'clientid' => $owner, 'link' => $type === 'contactperson' ? ['module' => 'contacts', 'controller' => 'contact', 'action' => $action, 'id' => $row['contact']]
				: ['module' => $module, 'controller' => $controller, 'action' => $open, 'id' => $row['id']]];
			// Drafts carry no document number yet.
			if ($number !== null && !(int)$row['number']) $row['number'] = null;
		}
		return $rows;
	}

	/**
	 * Stored mailbox messages assigned to a history object that the user may read now, for the merged history: the object
	 * itself, for a contact also its contact persons and the documents, processes, tasks and shop inquiries of this
	 * contact. Columns source, id and sortkey (receipt in local time of $zone); runs on the utf8mb4 mail connection.
	 * @param array{type: string, id: int} $object
	 */
	public function history(array $object, string $keyword, ?string $from, ?string $to, DateTimeZone $zone): ?Zend_Db_Select
	{
		$conditions = $this->objectLinks($object);
		if (!$conditions) return null;
		$db = Mail_Model_Database::adapter();
		$select = $db->select()->from(['m' => 'mailmessage'], ['source' => new Zend_Db_Expr("'mail'"), 'id' => 'm.id', 'sortkey' => new Zend_Db_Expr(self::localTime('m.receivedutc', $zone))])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where(self::visible())
			->where('m.id IN (SELECT l.mailmessageid FROM mailmessagelink l WHERE ' . $db->quoteInto('l.clientid = ?', $this->clientId) . ' AND (' . implode(' OR ', $conditions) . '))');
		$utc = static fn(string $day, int $days = 0) => (new DateTimeImmutable($day . ' 00:00:00', $zone))->modify('+' . $days . ' day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		if ($from !== null) $select->where('m.receivedutc >= ?', $utc($from));
		if ($to !== null) $select->where('m.receivedutc < ?', $utc($to, 1));
		if ($keyword !== '') Mail_Model_Inbox::search($select, $keyword);
		return $select;
	}

	/**
	 * The author's own messages sent from DEWAWI (Mail_Service_Send) assigned to a history object, for the merged history:
	 * only for their author, only with the current right on the object, and only while no imported copy of the same
	 * message assigned to this object is visible to the author (that copy is listed instead; a copy without this
	 * assignment, e.g. sent with the send permission alone, leaves the sent message listed). Columns source, id (mailsend) and sortkey.
	 */
	public function sends(array $object, string $keyword, ?string $from, ?string $to, DateTimeZone $zone): ?Zend_Db_Select
	{
		$conditions = $this->objectLinks($object);
		if (!$conditions) return null;
		$db = Mail_Model_Database::adapter();
		$time = 'COALESCE(s.finished, s.created)';
		$select = $db->select()->from(['s' => 'mailsend'], ['source' => new Zend_Db_Expr("'compose'"), 'id' => 's.id', 'sortkey' => new Zend_Db_Expr(self::localTime($time, $zone))])
			->join(['e' => 'emailmessage'], 'e.clientid = s.clientid AND e.id = s.emailmessageid', [])
			->where('s.clientid = ?', $this->clientId)->where('s.userid = ?', $this->userId)->where('s.state IN (?)', ['accepted', 'partial', 'unclear'])
			->where('s.mailboxid IS NULL OR EXISTS (SELECT 1 FROM mailboxuser su WHERE su.clientid = s.clientid AND su.mailboxid = s.mailboxid AND su.userid = s.userid)')
			->where('s.id IN (SELECT l.mailsendid FROM mailsendlink l WHERE ' . $db->quoteInto('l.clientid = ?', $this->clientId) . ' AND (' . implode(' OR ', $conditions) . '))')
			->where('NOT EXISTS (SELECT 1 FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid AND b.deleted = 0 JOIN mailboxuser mu ON mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid'
				. ' WHERE m.clientid = s.clientid AND m.id = s.mailmessageid AND mu.userid = s.userid AND m.serverremoved IS NULL AND m.serverdeleted IS NULL AND ' . self::visible()
				. ' AND EXISTS (SELECT 1 FROM mailmessagelink l WHERE l.clientid = m.clientid AND l.mailmessageid = m.id AND (' . implode(' OR ', $conditions) . ')))');
		$utc = static fn(string $day, int $days = 0) => (new DateTimeImmutable($day . ' 00:00:00', $zone))->modify('+' . $days . ' day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
		if ($from !== null) $select->where($time . ' >= ?', $utc($from));
		if ($to !== null) $select->where($time . ' < ?', $utc($to, 1));
		if ($keyword !== '') {
			$like = '%' . addcslashes($keyword, '%_\\') . '%';
			$select->where('e.subject LIKE ? OR e.recipient LIKE ? OR e.cc LIKE ?', $like);
		}
		return $select;
	}

	/** Details of the author's sent messages of a history page (sends()), keyed by attempt ID, with the objects in between. */
	public function sent(array $ids, ?array $object): array
	{
		if (!$ids) return [];
		$db = Mail_Model_Database::adapter();
		$rows = $db->fetchAll($db->select()->from(['s' => 'mailsend'], ['id', 'mailboxid', 'state', 'receivedutc' => new Zend_Db_Expr('COALESCE(s.finished, s.created)')])
			->join(['e' => 'emailmessage'], 'e.clientid = s.clientid AND e.id = s.emailmessageid', ['subject', 'recipient', 'cc', 'sender'])
			->joinLeft(['b' => 'mailbox'], 'b.clientid = s.clientid AND b.id = s.mailboxid', ['mailbox' => 'name'])
			->where('s.clientid = ?', $this->clientId)->where('s.userid = ?', $this->userId)->where('s.id IN (?)', array_map('intval', $ids)));
		$links = [];
		foreach ($db->fetchAll('SELECT mailsendid, targettype, targetclientid, targetid FROM mailsendlink WHERE clientid = ? AND mailsendid IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY id', [$this->clientId]) as $link)
			$links[(int)$link['mailsendid']][] = $link;
		$keys = [];
		foreach ($links as $list) foreach ($list as $row) $keys[] = [$row['targettype'], (int)$row['targetclientid'], (int)$row['targetid']];
		$targets = $this->targets($keys);
		$result = [];
		foreach ($rows as $row) {
			$row['recipients'] = array_map(fn($address) => ['address' => $address], array_values(array_filter(explode(',', $row['recipient'] . ',' . $row['cc']))));
			$row += ['direction' => 'out', 'attachmentcount' => 0, 'mailbox' => $row['mailbox'] ?? $row['sender'], 'via' => []];
			foreach ($links[(int)$row['id']] ?? [] as $link) {
				$key = $link['targettype'] . ':' . $link['targetid'];
				if (isset($targets[$key]) && !($object && $object['type'] === $link['targettype'] && (int)$object['id'] === (int)$link['targetid'])) $row['via'][] = $targets[$key];
			}
			$result[(int)$row['id']] = $row;
		}
		return $result;
	}

	// Link conditions (on l) of a history object; targets of types without view permission are left out. $visible: the
	// object is already known as a target the user may see (targets()).
	private function objectLinks(array $object, bool $visible = false): array
	{
		$link = fn(string $type, string $ids) => $this->db->quoteInto('(l.targettype = ?', $type) . $this->db->quoteInto(' AND l.targetclientid = ?', $this->owner($type)) . ' AND l.targetid ' . $ids . ')';
		if ($object['type'] !== 'contact') {
			return isset(self::TYPES[$object['type']]) && $this->allowed($object['type']) && ($visible || $this->targets([[$object['type'], $this->owner($object['type']), (int)$object['id']]])) ? [$link($object['type'], '= ' . (int)$object['id'])] : [];
		}
		$owner = $this->owner('contact');
		// A contact number that more than one contact of the tenant carries names no contact: the documents of that number
		// are left out, the contact's own links and those of its contact persons stay (as the contact overview and history).
		$number = $this->allowed('contact') ? $this->db->fetchOne('SELECT IF((SELECT COUNT(*) FROM contact d WHERE d.clientid = c.clientid AND d.contactid = c.contactid AND d.deleted = 0) = 1, c.contactid, 0)'
			. ' FROM contact c WHERE c.id = ? AND c.clientid = ? AND c.deleted = 0', [(int)$object['id'], $owner]) : false;
		if ($number === false) return [];
		$id = (int)$object['id'];
		$conditions = [$link('contact', '= ' . $id), $link('contactperson', 'IN (SELECT p.id FROM contactperson p WHERE ' . $this->db->quoteInto('p.parentid = ?', $id)
			. $this->db->quoteInto(' AND p.clientid = ?', $owner) . " AND p.module = 'contacts' AND p.controller = 'contact' AND p.deleted = 0)")];
		foreach (self::DOCUMENTS as $type) {
			if (!$this->allowed($type)) continue;
			// Shop inquiries keep the internal contact ID, all other documents the contact number.
			$contact = $type === 'inquiry' ? $id : (int)$number;
			if ($contact <= 0) continue;
			$conditions[] = $link($type, 'IN (SELECT d.id FROM ' . self::TYPES[$type][2] . ' d WHERE ' . $this->db->quoteInto('d.clientid = ?', $this->owner($type)) . ' AND d.deleted = 0'
				. $this->db->quoteInto(' AND d.contactid = ?', $contact) . ')');
		}
		return $conditions;
	}

	/**
	 * Messages assigned to an object (as history(): a contact with its contact persons and documents) or, without one, to
	 * the objects a search for $query finds (search(): at most SEARCH_LIMIT per type), as an SQL condition on m
	 * (mailmessage) for the list filter; only targets the user may see now, '0 = 1' when there is none.
	 * @param ?array{type: string, id: int} $object
	 */
	public function assignedTo(?array $object, string $query): string
	{
		if ($object !== null) $conditions = $this->objectLinks($object);
		else {
			// Found targets are visible already; a contact also brings its contact persons and documents.
			$conditions = $found = [];
			foreach ($this->search('', $query) as $row) {
				if ($row['type'] === 'contact') array_push($conditions, ...$this->objectLinks(['type' => 'contact', 'id' => $row['id']]));
				else $found[$row['type']][] = $row['id'];
			}
			foreach ($found as $type => $ids) $conditions[] = $this->db->quoteInto('(l.targettype = ?', $type) . $this->db->quoteInto(' AND l.targetclientid = ?', $this->owner($type))
				. $this->db->quoteInto(' AND l.targetid IN (?))', $ids);
		}
		return $conditions ? 'm.id IN (SELECT l.mailmessageid FROM mailmessagelink l WHERE ' . $this->db->quoteInto('l.clientid = ?', $this->clientId) . ' AND (' . implode(' OR ', array_unique($conditions)) . '))' : '0 = 1';
	}

	/**
	 * Open mail matters of an object for its record (the contact, process or document overview): the assigned messages
	 * (for a contact also those of its contact persons and documents, as history()) that the open view of the inbox lists
	 * for this user, in its order: due, urgent, to answer, to do, waiting, to check; done ones never. Only messages the user
	 * may read, with the object's view permission; a private reminder counts only for the member who set it. Reads stored
	 * states only (no AI call, nothing changed). The number and at most $limit rows (1 to 10). Per row, rank:
	 * Mail_Model_Inbox::OPEN_RANKS; deadline: the day people confirmed or the AI named (Y-m-d); followup: the earliest
	 * follow-up day of the team or the user's own reminder; need, waitingon: as people set them (Mail_Service_Follow);
	 * worker: who works on it in a shared mailbox. A row opens as mail/index/message/id/{id} (with origin "type:id" for the way back).
	 * @param array{type: string, id: int} $object
	 * @return array{total: int, rows: list<array{id: int, subject: ?string, fromname: ?string, fromaddress: ?string, receivedutc: string, mailbox: string, rank: string, deadline: ?string, followup: ?string, need: ?string, waitingon: ?string, worker: ?string}>}
	 */
	public function matters(array $object, int $limit = 3): array
	{
		$conditions = $this->objectLinks($object);
		if (!$conditions) return ['total' => 0, 'rows' => []];
		$assigned = 'm.id IN (SELECT l.mailmessageid FROM mailmessagelink l WHERE ' . $this->db->quoteInto('l.clientid = ?', $this->clientId) . ' AND (' . implode(' OR ', $conditions) . '))';
		$open = (new Mail_Model_Inbox())->assigned($assigned, new DateTimeZone(date_default_timezone_get()), max(1, min(10, $limit)));
		$rows = array_map(fn(array $row) => ['id' => (int)$row['id'], 'subject' => $row['subject'], 'fromname' => $row['fromname'], 'fromaddress' => $row['fromaddress'],
			'receivedutc' => $row['receivedutc'], 'mailbox' => $row['mailbox'], 'rank' => Mail_Model_Inbox::OPEN_RANKS[(int)$row['openrank']], 'deadline' => $row['duedate'], 'followup' => $row['followup'],
			'need' => $row['need'], 'waitingon' => $row['waitingon'], 'worker' => $row['mailboxtype'] === 'shared' && $row['workstate'] === 'progress' ? $row['workname'] : null], $open['rows']);
		return ['total' => $open['total'], 'rows' => $rows];
	}

	/**
	 * Open mail matters of several objects at once, for a record that names others (the documents of its case): per object
	 * "type:id" the number of its open matters and the highest rank (Mail_Model_Inbox::OPEN_RANKS), counted as matters()
	 * counts them, with the same access and permissions. Objects without permission or without open matters are missing.
	 * One grouped read per MATTERS_FOR objects.
	 * @param list<array{type: string, id: int}> $objects
	 * @return array<string, array{total: int, rank: string}>
	 */
	public function mattersFor(array $objects): array
	{
		$objects = array_map(static fn(array $object) => ['type' => (string)$object['type'], 'id' => (int)$object['id']], $objects);
		// The objects other than contacts checked together (one query per type), contacts one by one as matters() does.
		$visible = $this->targets(array_map(fn(array $object) => [$object['type'], isset(self::TYPES[$object['type']]) ? $this->owner($object['type']) : 0, $object['id']],
			array_filter($objects, static fn(array $object) => $object['type'] !== 'contact')));
		$assigned = [];
		foreach ($objects as $object) {
			$key = $object['type'] . ':' . $object['id'];
			if (isset($assigned[$key]) || ($object['type'] !== 'contact' && !isset($visible[$key])) || !($conditions = $this->objectLinks($object, $object['type'] !== 'contact'))) continue;
			$assigned[$key] = 'm.id IN (SELECT l.mailmessageid FROM mailmessagelink l WHERE ' . $this->db->quoteInto('l.clientid = ?', $this->clientId) . ' AND (' . implode(' OR ', $conditions) . '))';
		}
		$result = [];
		$inbox = new Mail_Model_Inbox();
		foreach (array_chunk($assigned, self::MATTERS_FOR, true) as $chunk) $result += $inbox->assignedFor($chunk, new DateTimeZone(date_default_timezone_get()));
		return $result;
	}

	/**
	 * Details of mailbox messages of a history page, keyed by ID: still only those the user may read; "via" names the
	 * assigned objects in between (for a contact: the contact person or document the message is assigned to).
	 */
	public function messages(array $ids, ?array $object): array
	{
		if (!$ids) return [];
		$db = Mail_Model_Database::adapter();
		$rows = $db->fetchAll($db->select()->from(['m' => 'mailmessage'], ['id', 'mailboxid', 'folder', 'fromname', 'fromaddress', 'recipients', 'subject', 'receivedutc', 'attachmentcount' => new Zend_Db_Expr(Mail_Model_Inbox::files()), 'parsestatus'])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', ['mailbox' => 'name'])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where(self::visible())->where('m.id IN (?)', array_map('intval', $ids)));
		$stored = $this->stored(array_column($rows, 'id'));
		$keys = [];
		foreach ($stored as $links) foreach ($links as $row) $keys[] = [$row['targettype'], (int)$row['targetclientid'], (int)$row['targetid']];
		$targets = $this->targets($keys);
		$own = $this->own();
		$result = [];
		foreach ($rows as $row) {
			$row['recipients'] = $row['recipients'] !== null ? (array)json_decode($row['recipients'], true) : [];
			$row['direction'] = in_array(mb_strtolower((string)$row['fromaddress']), $own, true) ? 'out' : 'in';
			$row['via'] = [];
			foreach ($stored[(int)$row['id']] ?? [] as $link) {
				$key = $link['targettype'] . ':' . $link['targetid'];
				if (isset($targets[$key]) && !($object && $object['type'] === $link['targettype'] && (int)$object['id'] === (int)$link['targetid'])) $row['via'][] = $targets[$key];
			}
			$result[(int)$row['id']] = $row;
		}
		return $result;
	}

	/**
	 * Receipt times (UTC, Y-m-d H:i:s) of the messages $ids this user may read now (membership, released folders, personal
	 * mailboxes for their owner), keyed by ID; any other message (unreadable, foreign, deleted) is missing, without telling
	 * which. Nothing else of a message is given: the source note of an attachment filed to a record, linked to
	 * mail/index/message/id/{id}, which checks the access again.
	 * @param list<int> $ids
	 * @return array<int, string>
	 */
	public function sources(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
		if (!$ids) return [];
		$db = Mail_Model_Database::adapter();
		return $db->fetchPairs($db->select()->from(['m' => 'mailmessage'], ['id', 'receivedutc'])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', [])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where(self::visible())->where('m.id IN (?)', $ids));
	}

	/**
	 * Mailbox messages the user may assign to an object from the object's page: readable and changeable now, matching
	 * the search, not yet assigned to it; newest first, at most SEARCH_LIMIT, each with the version of its assignments.
	 */
	public function candidates(array $object, string $query): array
	{
		$query = mb_substr(trim(preg_replace('/\s+/u', ' ', $query) ?? ''), 0, 200, 'UTF-8');
		if ($query === '' || !isset(self::TYPES[$object['type']]) || !$this->targets([[$object['type'], $this->owner($object['type']), (int)$object['id']]])) return [];
		$db = Mail_Model_Database::adapter();
		$select = $db->select()->from(['m' => 'mailmessage'], ['id', 'fromname', 'fromaddress', 'subject', 'receivedutc'])
			->join(['b' => 'mailbox'], 'b.clientid = m.clientid AND b.id = m.mailboxid', ['mailbox' => 'name'])
			->join(['mu' => 'mailboxuser'], 'mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid', [])
			->where('m.clientid = ?', $this->clientId)->where('mu.userid = ?', $this->userId)->where('b.deleted = 0')->where(self::visible())->where($this->writable())
			->where('NOT EXISTS (SELECT 1 FROM mailmessagelink x WHERE x.clientid = m.clientid AND x.mailmessageid = m.id AND ' . $db->quoteInto('x.targettype = ?', $object['type'])
				. $db->quoteInto(' AND x.targetclientid = ?', $this->owner($object['type'])) . $db->quoteInto(' AND x.targetid = ?', (int)$object['id']) . ')')
			->order(['m.receivedutc DESC', 'm.id DESC'])->limit(self::SEARCH_LIMIT);
		Mail_Model_Inbox::search($select, $query);
		$rows = $db->fetchAll($select);
		$stored = $this->stored(array_column($rows, 'id'));
		foreach ($rows as &$row) $row['state'] = self::state($stored[(int)$row['id']] ?? []);
		return $rows;
	}

	/** SQL converting a UTC datetime column into local time of a zone, exact across daylight saving changes. */
	public static function localTime(string $column, DateTimeZone $zone): string
	{
		$transitions = $zone->getTransitions(strtotime('1990-01-01 00:00:00 UTC'), time() + 2 * 366 * 86400) ?: [['offset' => 0]];
		$offset = (int)$transitions[0]['offset'];
		$sql = '';
		foreach (array_slice($transitions, 1) as $transition) {
			$sql .= " WHEN $column < '" . gmdate('Y-m-d H:i:s', (int)$transition['ts']) . "' THEN $column + INTERVAL $offset SECOND";
			$offset = (int)$transition['offset'];
		}
		return $sql === '' ? "($column + INTERVAL $offset SECOND)" : "(CASE$sql ELSE $column + INTERVAL $offset SECOND END)";
	}

	/** Document numbers named in a subject, by target type: "Rückfrage zu Angebot 47123", "Invoice No. 12". */
	public static function hints(string $subject): array
	{
		$hints = [];
		foreach (self::HINTS as $words => $types) {
			if (!preg_match_all('/(?<![\p{L}\p{N}])(?:' . $words . ')\.?(?:[ \t]*(?:nr\.?|no\.?|nummer|number|#|:))*[ \t]*#?[ \t]*([0-9]{1,11})(?![\p{L}\p{N}])/iu', $subject, $matches)) continue;
			foreach ($matches[1] as $number) foreach ($types as $type) if (count($hints[$type] ?? []) < self::HINT_LIMIT) $hints[$type][(int)$number] = (int)$number;
		}
		return array_map('array_values', $hints);
	}

	/**
	 * DEEC references in a text: "47123/10045" (document number/customer number), each part of five to eleven digits and
	 * not part of a longer number, date or code; at most REFERENCE_LIMIT different pairs.
	 * @return list<array{int, int}>
	 */
	public static function references(string $text): array
	{
		preg_match_all('#(?<![\p{L}\p{N}/]|[\p{N}][.,:-])([0-9]{5,11})[ \t]*/[ \t]*([0-9]{5,11})(?![\p{L}\p{N}/]|[.,:-][\p{N}])#u', $text, $matches, PREG_SET_ORDER);
		$pairs = [];
		foreach ($matches as $match) if (count($pairs) < self::REFERENCE_LIMIT) $pairs[$match[1] . '/' . $match[2]] = [(int)$match[1], (int)$match[2]];
		return array_values($pairs);
	}

	/** Own addresses of the mail tenant: never suggested as a contact. */
	private function own(): array
	{
		return array_map(fn($address) => mb_strtolower((string)$address), $this->db->fetchCol('SELECT address FROM mailbox WHERE clientid = ? AND deleted = 0 AND address IS NOT NULL', [$this->clientId]));
	}

	/**
	 * Addresses of a message for contact suggestions: the sender, for messages sent from an own address the external
	 * recipients; copies and reply addresses only as labelled hints. Own mailbox addresses are left out.
	 * @return array<string, string> address => role (from, to, cc, replyto)
	 */
	public function addresses(array $message): array
	{
		$own = $this->own();
		$sent = in_array(mb_strtolower((string)$message['fromaddress']), $own, true);
		$list = $sent ? array_map(fn($item) => [$item['address'] ?? '', 'to'], $message['recipients']) : [[(string)$message['fromaddress'], 'from']];
		foreach ($message['cc'] as $item) $list[] = [$item['address'] ?? '', 'cc'];
		foreach ($message['replyto'] as $item) $list[] = [$item['address'] ?? '', 'replyto'];
		$addresses = [];
		foreach ($list as [$address, $role]) {
			$address = mb_strtolower((string)DEEC_Filter::email((string)$address));
			if ($address === '' || !DEEC_Filter::isValidEmail($address) || in_array($address, $own, true) || isset($addresses[$address])) continue;
			$addresses[$address] = $role;
			if (count($addresses) >= 20) break;
		}
		return $addresses;
	}

	/**
	 * Contacts and contact persons whose active email entry is exactly one of the addresses (no domain or plus-address
	 * merging), within the contact tenant and the view permission; deleted entries and deleted contacts never match.
	 * @return array<string, array> address => display rows
	 */
	public function matches(array $addresses): array
	{
		if (!$addresses || !$this->allowed('contact')) return [];
		$rows = $this->db->fetchAll("SELECT e.email, IF(e.controller = 'contact', e.parentid, NULL) AS contactid, IF(e.controller = 'contactperson', e.parentid, NULL) AS personid FROM email e"
			. " WHERE e.clientid = ? AND e.deleted = 0 AND e.module = 'contacts' AND e.controller IN ('contact', 'contactperson') AND " . $this->db->quoteInto('e.email IN (?)', array_keys($addresses)) . ' ORDER BY e.id LIMIT 50',
			[$this->owner('contact')]);
		$keys = [];
		foreach ($rows as $row) {
			$keys[] = $row['contactid'] !== null ? ['contact', $this->owner('contact'), (int)$row['contactid']] : ['contactperson', $this->owner('contact'), (int)$row['personid']];
		}
		$targets = $this->targets($keys);
		$matches = [];
		foreach ($rows as $index => $row) {
			$key = $keys[$index][0] . ':' . $keys[$index][2];
			$address = mb_strtolower($row['email']);
			foreach ($addresses as $candidate => $role) if (mb_strtolower($candidate) === $address && isset($targets[$key])) $matches[$candidate][$key] = $targets[$key];
		}
		return array_map('array_values', $matches);
	}

	/**
	 * Suggestions for a message, never stored: contacts from the addresses, documents from subject hints, the assignments
	 * of earlier messages of the conversation. Linked targets and targets the user removed from this message are left out.
	 */
	public function suggestions(array $message, array $thread = []): array
	{
		$id = (int)$message['id'];
		$linked = [];
		foreach ($this->stored([$id])[$id] ?? [] as $row) $linked[$row['targettype'] . ':' . $row['targetid']] = true;
		foreach ($this->db->fetchCol("SELECT CONCAT(targettype, ':', targetid) FROM mailmessagelinklog WHERE clientid = ? AND mailmessageid = ? AND action IN ('unlinked', 'corrected')", [$this->clientId, $id]) as $key) $linked[$key] = true;
		$addresses = $this->addresses($message);
		$matches = $this->matches($addresses);
		$contacts = [];
		$position = 0;
		foreach ($addresses as $address => $role) {
			$position++;
			$rows = array_values(array_filter($matches[$address] ?? [], fn(array $row) => !isset($linked[$row['type'] . ':' . $row['id']])));
			$known = isset($matches[$address]);
			// position: the address's place among addresses(), which a request names instead of the address itself.
			if ($rows || (!$known && in_array($role, ['from', 'to'], true))) $contacts[] = ['address' => $address, 'position' => $position, 'role' => $role, 'targets' => $rows, 'known' => $known];
		}
		$documents = [];
		foreach (self::hints((string)$message['subject']) as $type => $numbers) {
			if (!$this->allowed($type)) continue;
			$column = self::TYPES[$type][3] ?? 'id';
			foreach ($this->fetch($type, $this->db->quoteInto('t.' . $column . ' IN (?)', $numbers), self::SEARCH_LIMIT) as $row) {
				if (!isset($linked[$type . ':' . $row['id']])) $documents[$type . ':' . $row['id']] = $row;
			}
		}
		// DEEC references (subject and text): a sales document of the first number whose customer has the second number is
		// suggested with that reference; several such documents need the subject's document word to pick one. A reference
		// that fits no document of its customer while the number belongs to another customer is named and the documents of
		// that number are not suggested: nothing contradictory is offered for assignment. An assignment is always chosen.
		$references = [];
		foreach (self::references((string)$message['subject'] . "\n" . mb_substr((string)($message['bodytext'] ?? ''), 0, self::REFERENCE_TEXT, 'UTF-8')) as [$number, $customer]) {
			$reference = $number . '/' . $customer;
			$types = array_values(array_filter(self::REFERENCE_TYPES, fn(string $type) => $this->allowed($type)));
			$found = $other = [];
			foreach ($types as $type) {
				$where = $this->number($type, (string)$number);
				foreach ($this->fetch($type, $where . $this->db->quoteInto(' AND t.contactid = ?', $customer), self::SEARCH_LIMIT) as $row) $found[$type . ':' . $row['id']] = $row;
				foreach ($this->fetch($type, $where . $this->db->quoteInto(' AND t.contactid <> ?', $customer), self::SEARCH_LIMIT) as $row) $other[$type . ':' . $row['id']] = $row;
			}
			$hinted = array_intersect_key($found, $documents);
			$pick = count($found) === 1 ? $found : (count($hinted) === 1 ? $hinted : []);
			if ($pick) {
				foreach ($pick as $key => $row) if (!isset($linked[$key])) $documents[$key] = ['deec' => $reference] + $row;
			} elseif ($found) {
				$references[] = ['reference' => $reference, 'reason' => 'ambiguous'];
			} elseif ($other) {
				$documents = array_diff_key($documents, $other);
				$references[] = ['reference' => $reference, 'reason' => 'contradiction'];
			}
		}
		// A document together with its partner: the person or contact the sender matched when it belongs to the same
		// contact, otherwise the document's own contact; another partner is never swapped in.
		$partners = [];
		foreach ($documents as $key => $document) {
			if ($document['contact'] === null || $document['type'] === 'contact') continue;
			$partner = null;
			foreach ($contacts as $contact) foreach ($contact['targets'] as $target) if ($target['contact'] === $document['contact'] && in_array($contact['role'], ['from', 'to'], true)) $partner ??= $target;
			$partner ??= $this->targets([['contact', $this->owner('contact'), $document['contact']]])['contact:' . $document['contact']] ?? null;
			if ($partner && !isset($linked[$partner['type'] . ':' . $partner['id']])) $partners[$key] = $partner;
		}
		$conversation = [];
		$earlier = array_map(fn(array $row) => (int)$row['id'], array_filter($thread, fn(array $row) => (int)$row['id'] !== $id));
		$keys = [];
		foreach ($this->stored($earlier) as $rows) foreach ($rows as $row) $keys[] = [$row['targettype'], (int)$row['targetclientid'], (int)$row['targetid']];
		foreach ($this->targets($keys) as $key => $target) if (!isset($linked[$key])) $conversation[$key] = $target;
		return ['contacts' => $contacts, 'documents' => array_values($documents), 'partners' => $partners, 'conversation' => array_values($conversation), 'references' => $references];
	}

	/** Bounded search of one target type (or all permitted ones) by number, name, address or title. */
	public function search(string $type, string $query): array
	{
		$query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
		$query = mb_substr($query, 0, 100, 'UTF-8');
		if (mb_strlen($query, 'UTF-8') < 2 && !ctype_digit($query)) return [];
		$types = $type === '' ? array_keys(self::TYPES) : (isset(self::TYPES[$type]) ? [$type] : []);
		$results = [];
		foreach ($types as $type) {
			if (!$this->allowed($type)) continue;
			if ($type === 'contact') {
				$ids = array_map(fn(array $row) => (int)$row['id'], (new Contacts_Model_DbTable_Contact())->suggestContacts($query, $this->owner('contact'), self::SEARCH_LIMIT));
				$found = $ids ? $this->fetch('contact', $this->db->quoteInto('t.id IN (?)', $ids)) : [];
			} else {
				// An exact number comes before references that contain the same digits.
				$found = $this->fetch($type, $this->condition($type, $query), self::SEARCH_LIMIT, ctype_digit($query) ? $this->number($type, $query) : null);
			}
			foreach ($found as $row) $results[] = $row;
		}
		return $results;
	}

	// Search condition of a target type: digits are the exact number or a number within the reference, otherwise every
	// word in the partner name, the title or the reference.
	private function condition(string $type, string $query): string
	{
		$reference = in_array($type, self::REFERENCES, true);
		if (ctype_digit($query)) return $this->number($type, $query) . ($reference ? ' OR ' . $this->db->quoteInto('t.reference REGEXP ?', '(^|[^[:alnum:]])' . $query . '([^[:alnum:]]|$)') : '');
		$fields = match ($type) {
			'contactperson' => ['t.firstname', 't.lastname', 'c.name1'],
			'inquiry' => ['c.name1', 'c.name2'],
			'process' => ['t.title', 't.billingname1', 't.reference'],
			'task' => ['t.title', 't.billingname1'],
			default => ['t.billingname1', 't.billingname2', 't.title', 't.subject', ...($reference ? ['t.reference'] : [])],
		};
		$parts = [];
		foreach (array_slice(explode(' ', $query), 0, 5) as $word) {
			$like = $this->db->quote('%' . addcslashes($word, '\\%_') . '%');
			$parts[] = '(' . implode(' OR ', array_map(fn($field) => $field . ' LIKE ' . $like, $fields)) . ')';
		}
		return implode(' AND ', $parts);
	}

	private function number(string $type, string $digits): string
	{
		return $this->db->quoteInto('t.' . (self::TYPES[$type][3] ?? 'id') . ' = ?', (int)$digits);
	}

	/** Parses "type:id" keys of a request into the fixed target types; anything else is rejected. */
	public static function keys(array $values): array
	{
		$keys = [];
		foreach ($values as $value) {
			if (!is_string($value) || !preg_match('/^([a-z]+):([1-9][0-9]{0,10})$/D', $value, $parts) || !isset(self::TYPES[$parts[1]])) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$keys[$parts[1] . ':' . $parts[2]] = [$parts[1], (int)$parts[2]];
		}
		if (count($keys) > self::MAX_CHANGES) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return array_values($keys);
	}

	/**
	 * Changes the assignments of a message in one transaction: links $add, removes $remove; a correction does both. The
	 * request names the version of the assignments the user saw: a change that is already in effect (a repeated click)
	 * succeeds without a further entry, a different change on an outdated view is rejected. Each target is checked
	 * against its module permission and current tenant on every save.
	 * @return bool whether anything changed
	 * @throws RuntimeException 404 (message or target not visible), 403 (MAIL_LINK_DENIED: visible, but no edit right), 409 (changed meanwhile)
	 */
	public function change(int $id, string $state, array $add, array $remove, ?callable $create = null): bool
	{
		$this->db->beginTransaction();
		try {
			$changed = $this->apply($id, $state, $add, $remove, $create);
			$this->db->commit();
			return $changed;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	private function apply(int $id, string $state, array $add, array $remove, ?callable $create): bool
	{
		$access = $this->access($id, true);
		if (!$access['canlink']) throw new RuntimeException('MAIL_LINK_DENIED', 403);
		$stored = $this->stored([$id])[$id] ?? [];
		$current = [];
		foreach ($stored as $row) $current[$row['targettype'] . ':' . $row['targetid']] = $row;
		// A created contact is linked like a chosen one; it exists only inside this transaction until the commit.
		if ($create) $add[] = $create();
		// Every requested target must be visible now, also one that is linked already: "unchanged" would reveal a hidden link.
		$valid = $this->targets(array_map(fn(array $key) => [$key[0], $this->owner($key[0]), $key[1]], $add));
		foreach ($add as [$type, $target]) if (!isset($valid[$type . ':' . $target])) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$added = array_filter($add, fn(array $key) => !isset($current[$key[0] . ':' . $key[1]]));
		$removed = array_filter($remove, fn(array $key) => isset($current[$key[0] . ':' . $key[1]]));
		if (!$added && !$removed) return false;
		if (!hash_equals(self::state($stored), $state)) throw new RuntimeException('MAIL_LINK_CONFLICT', 409);
		// Removing needs the target to be visible too: a hidden assignment stays as it is.
		$visible = $this->targets(array_map(fn(array $key) => [$key[0], (int)$current[$key[0] . ':' . $key[1]]['targetclientid'], $key[1]], $removed));
		foreach ($removed as [$type, $target]) if (!isset($visible[$type . ':' . $target])) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$now = gmdate('Y-m-d H:i:s');
		$correction = $added && $removed;
		foreach ($removed as [$type, $target]) {
			$row = $current[$type . ':' . $target];
			$this->db->delete('mailmessagelink', ['clientid = ?' => $this->clientId, 'mailmessageid = ?' => $id, 'targettype = ?' => $type, 'targetclientid = ?' => (int)$row['targetclientid'], 'targetid = ?' => $target]);
			$this->log($id, $correction ? 'corrected' : 'unlinked', $type, (int)$row['targetclientid'], $target, $now);
		}
		foreach ($added as [$type, $target]) {
			$this->db->insert('mailmessagelink', ['clientid' => $this->clientId, 'mailmessageid' => $id, 'targettype' => $type, 'targetclientid' => $this->owner($type), 'targetid' => $target, 'created' => $now, 'createdby' => $this->userId]);
			$this->log($id, 'linked', $type, $this->owner($type), $target, $now);
		}
		return true;
	}

	private function log(int $id, string $action, string $type, int $client, int $target, string $now): void
	{
		$this->db->insert('mailmessagelinklog', ['clientid' => $this->clientId, 'mailmessageid' => $id, 'action' => $action, 'targettype' => $type, 'targetclientid' => $client, 'targetid' => $target, 'actor' => $this->userId, 'created' => $now]);
	}

	/**
	 * Creates a contact (company or person with roles) or a contact person of an existing contact for an address of the
	 * message and links it, in the transaction of the link: nothing is left behind when either fails. Uses the regular
	 * contact numbering, roles and email entry (with its suppression handling); an address that already belongs to an
	 * active contact is not created twice, and existing contact data is never overwritten.
	 * @throws RuntimeException 403 without the contact edit permission, 409 when the address is known meanwhile
	 */
	public function create(int $id, string $state, string $address, array $values): array
	{
		if (!$this->permission->hasActionPermission('contacts', 'contact', 'edit') || !$this->permission->hasActionPermission('contacts', 'contact', 'add')) throw new RuntimeException('MAIL_DENIED', 403);
		$message = $this->access($id);
		if (!$message['canlink']) throw new RuntimeException('MAIL_LINK_DENIED', 403);
		// Only an address of this message: sender, recipients, copies or reply address.
		$headers = $this->db->fetchRow('SELECT fromaddress, recipients, cc, replyto FROM mailmessage WHERE clientid = ? AND id = ?', [$this->clientId, $id]);
		foreach (['recipients', 'cc', 'replyto'] as $field) $headers[$field] = $headers[$field] !== null ? (array)json_decode($headers[$field], true) : [];
		$address = mb_strtolower($address);
		if (!isset($this->addresses($headers)[$address])) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$created = [];
		$this->change($id, $state, [], [], function () use ($address, $values, &$created): array {
			$owner = $this->owner('contact');
			$capture = new Contacts_Service_ContactCapture($owner);
			// The contact counter row serializes creations in this tenant; the address check below then sees every
			// contact committed before.
			$capture->lock();
			if ($this->matches([$address => 'from'])) throw new RuntimeException('MAIL_LINK_KNOWN', 409);
			if (($values['parent'] ?? 0) > 0) {
				$parent = $this->targets([['contact', $owner, (int)$values['parent']]])['contact:' . (int)$values['parent']] ?? null;
				if (!$parent) throw new RuntimeException('MAIL_NOT_FOUND', 404);
				$person = $capture->person((int)$parent['id'], ['firstname' => $values['firstname'] ?? '', 'lastname' => $values['lastname'] ?? '', 'email' => $address]);
				return $created = ['contactperson', $person];
			}
			$contact = $capture->contact(['name1' => $values['name1'], 'firstname' => $values['firstname'] ?? '', 'lastname' => $values['lastname'] ?? '', 'email' => $address], $values['roles']);
			return $created = ['contact', $contact];
		});
		return $created;
	}
}
