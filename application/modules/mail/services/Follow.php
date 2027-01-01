<?php

/**
 * The open matter of a message as people decide it, and follow-ups ("Wiedervorlage"), set at the message itself. The
 * matter (mailfollow, userid 0) holds what is to be done (need: reply, internal, waiting with whom we wait for), a deadline
 * a person confirmed or removed and the team's follow-up day; in a personal mailbox its owner sets it, in a shared one the
 * members with the edit permission. Members of a shared mailbox may also keep a private reminder (userid of that member)
 * that nobody else sees. An AI check never changes any of it. Every change, and every change of the processing state of a
 * shared mailbox (Mail_Model_Inbox::work()), is logged with who and when (mailfollowlog), as fixed codes only. Days are
 * days of the tenant time zone. Nothing here sends, moves or closes a message, and no reminder leaves DEWAWI.
 */
class Mail_Service_Follow
{
	public const NEEDS = ['reply', 'internal', 'waiting'];
	public const WAITING = ['customer', 'supplier', 'internal'];
	public const LOG = 20;
	// The fields of the matter each op of change() sets.
	private const FIELDS = ['need' => ['need', 'waitingon'], 'deadline' => ['deadlineset', 'deadline'], 'followup' => ['followup']];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;
	private DateTimeZone $zone;

	public function __construct(DateTimeZone $zone, ?Zend_Db_Adapter_Abstract $db = null)
	{
		$context = DEEC_Mail_Access::context();
		if (!$context) throw new RuntimeException('MAIL_DENIED', 403);
		[$this->clientId, $this->userId] = $context;
		$this->db = $db ?? Mail_Model_Database::adapter();
		$this->zone = $zone;
	}

	/** Today in the tenant time zone. */
	public function today(): DateTimeImmutable
	{
		return new DateTimeImmutable('today', $this->zone);
	}

	/**
	 * What the message page shows for a message the user may read (Mail_Model_Inbox::message()): the matter, this user's
	 * private reminder, whether the user may change the matter (editors of a shared, the owner of a personal mailbox) and
	 * keep a private reminder (members of a shared mailbox), the AI deadline in its words with the day it names (a proposal
	 * to confirm, only while the mailbox's hints are shown), and the latest changes this user may see.
	 */
	public function state(array $message): array
	{
		$rows = $this->db->fetchAssoc('SELECT userid, need, waitingon, deadlineset, deadline, followup, revision, changedby, changed FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid IN (0, ?)',
			[$this->clientId, (int)$message['id'], $this->userId]);
		// The AI deadline only while the mailbox's hints are shown to this user (Mail_Model_Inbox); confirmed deadlines stay.
		$shown = Mail_Service_Ai::enabled($this->clientId) && $message['aimode'] !== 'off' && (int)$message['aireleased'];
		$ai = $shown ? ($this->db->fetchRow('SELECT deadline, duedate FROM mailai WHERE clientid = ? AND mailmessageid = ? AND checked IS NOT NULL', [$this->clientId, (int)$message['id']]) ?: null) : null;
		$log = $this->db->fetchAll('SELECT l.userid, l.action, l.value, l.created, u.name AS actorname, t.name AS targetname FROM mailfollowlog l LEFT JOIN user u ON u.id = l.actor AND u.clientid = l.clientid'
			. " LEFT JOIN user t ON l.action = 'assign' AND t.id = l.value AND t.clientid = l.clientid WHERE l.clientid = ? AND l.mailmessageid = ? AND l.userid IN (0, ?) ORDER BY l.id DESC LIMIT " . self::LOG, [$this->clientId, (int)$message['id'], $this->userId]);
		return ['matter' => $rows[0] ?? null, 'private' => $rows[$this->userId] ?? null, 'canedit' => $this->editor($message), 'canremind' => $message['mailboxtype'] === 'shared',
			'ai' => $ai && (string)$ai['deadline'] !== '' ? $ai : null, 'log' => $log, 'today' => $this->today()->format('Y-m-d')];
	}

	/**
	 * Changes the matter or the private reminder of a message, bound to the revision of the matter the page showed (0
	 * without one), so two members never overwrite each other unseen; a private reminder belongs to its user alone.
	 * op: need (value reply, internal, waiting with waitingon, or auto: as the hints say), deadline (value a day, none to
	 * remove it, auto: the AI's day again), followup (value tomorrow, week, a day or none; scope team or private).
	 * @return string notice key
	 * @throws RuntimeException 404 (not visible, invalid values), 403 (no permission), 409 (changed meanwhile)
	 */
	public function change(array $message, string $op, string $value, int $revision, string $waitingon = '', string $scope = 'team'): string
	{
		$private = $op === 'followup' && $scope === 'private';
		if (!in_array($op, ['need', 'deadline', 'followup'], true) || !in_array($scope, ['team', 'private'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if ($private ? $message['mailboxtype'] !== 'shared' : !$this->editor($message)) throw new RuntimeException('MAIL_DENIED', 403);
		$values = match ($op) {
			'need' => $this->need($value, $waitingon),
			'deadline' => $value === 'auto' ? ['deadlineset' => 0, 'deadline' => null] : ['deadlineset' => 1, 'deadline' => $value === 'none' ? null : $this->day($value, false)],
			'followup' => ['followup' => $this->followup($value)],
		};
		// The private reminder needs no revision: only its user changes it.
		$changed = $this->store($message, $private ? $this->userId : 0, $values, $private ? null : $revision, [$op => self::code($op, $values)]);
		return $changed ? 'follow_' . $op : 'follow_unchanged';
	}

	/**
	 * What one op of the team's matter holds now (the fields change() sets for it) and the revision of the matter, read
	 * before a decision taken in a row of the list, so restore() can take it back.
	 * @return array{values: array, revision: int}
	 */
	public function before(array $message, string $op): array
	{
		$fields = self::FIELDS[$op] ?? throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$row = $this->db->fetchRow('SELECT revision, ' . implode(', ', $fields) . ' FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid = 0', [$this->clientId, (int)$message['id']]) ?: [];
		$values = array_map(static fn(string $field) => $row[$field] ?? ($field === 'deadlineset' ? 0 : null), array_combine($fields, $fields));
		return ['values' => $values, 'revision' => (int)($row['revision'] ?? 0)];
	}

	/**
	 * Takes a decision of a row back ("Rückgängig"): the values before() read for the op, bound to the revision the decision
	 * left, so a change made since (by anyone) is never overwritten; logged like a change. The values come from the
	 * session of the user who decided, never from a request; the editor right is checked again.
	 * @throws RuntimeException 403 (no permission), 404 (unknown op), 409 (changed meanwhile)
	 */
	public function restore(array $message, string $op, array $values, int $revision): void
	{
		$fields = self::FIELDS[$op] ?? throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if (!$this->editor($message)) throw new RuntimeException('MAIL_DENIED', 403);
		$values = array_intersect_key($values, array_flip($fields));
		if (count($values) !== count($fields)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		if (!$this->store($message, 0, $values, $revision, [$op => self::code($op, $values)])) throw new RuntimeException('MAIL_FOLLOW_CONFLICT', 409);
	}

	/** The revision of the team's matter now (0 without one). */
	public function revision(array $message): int
	{
		return (int)$this->db->fetchOne('SELECT revision FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid = 0', [$this->clientId, (int)$message['id']]);
	}

	// The fixed code of a change for the history (mailfollowlog), as change() and restore() log it.
	private static function code(string $op, array $values): string
	{
		return match ($op) {
			'need' => $values['need'] === null ? 'auto' : $values['need'] . ($values['waitingon'] !== null ? '.' . $values['waitingon'] : ''),
			'deadline' => (int)$values['deadlineset'] ? ($values['deadline'] ?? 'none') : 'auto',
			'followup' => $values['followup'] ?? 'none',
		};
	}

	/**
	 * Waiting for an answer after a reply (Mail_IndexController::replyAction()): with whom we wait and the team's follow-up
	 * day, as one change of the matter bound to the revision the list showed, with both entries in its history.
	 * check() is the same test without a change, before the reply is sent.
	 * @throws RuntimeException 404 (invalid values), 403 (no permission), 409 (changed meanwhile)
	 */
	public function wait(array $message, string $waitingon, string $day, int $revision): void
	{
		$values = $this->waiting($message, $waitingon, $day);
		$this->store($message, 0, $values, $revision, ['need' => 'waiting.' . $values['waitingon'], 'followup' => $values['followup']]);
	}

	public function check(array $message, string $waitingon, string $day, int $revision): void
	{
		$this->waiting($message, $waitingon, $day);
		$current = $this->db->fetchOne('SELECT revision FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid = 0', [$this->clientId, (int)$message['id']]);
		if ((int)$current !== $revision) throw new RuntimeException('MAIL_FOLLOW_CONFLICT', 409);
	}

	/** The day a number of working days (Monday to Friday) after today, as the list proposes waiting for an answer. */
	public function workdays(int $days): string
	{
		$day = $this->today();
		while ($days > 0) { $day = $day->modify('+1 day'); if ((int)$day->format('N') <= 5) $days--; }
		return $day->format('Y-m-d');
	}

	/** The revision of the matter (0 without one) and with whom it waits, as the list offers waiting after a reply. */
	public function matter(array $message): array
	{
		$row = $this->db->fetchRow('SELECT revision, need, waitingon FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid = 0', [$this->clientId, (int)$message['id']]);
		return ['revision' => (int)($row['revision'] ?? 0), 'waitingon' => ($row['need'] ?? null) === 'waiting' ? $row['waitingon'] : null, 'canedit' => $this->editor($message)];
	}

	/**
	 * With whom we wait after a reply to these addresses, when it is certain: what the matter already waits for; internal
	 * when every address is one of the tenant's users or mailboxes; otherwise the roles of the one contact each address
	 * belongs to (Mail_Service_Links::matches(), within the contact tenant and the view permission): supplier for
	 * suppliers only, customer for customers and prospects without the supplier role. Null when it is not certain.
	 */
	public function counterpart(array $message, array $addresses): ?string
	{
		$waiting = $this->matter($message)['waitingon'];
		if ($waiting !== null) return $waiting;
		if (!$addresses) return null;
		$own = array_map('strtolower', array_merge($this->db->fetchCol('SELECT email FROM user WHERE clientid = ? AND deleted = 0', [$this->clientId]),
			$this->db->fetchCol('SELECT address FROM mailbox WHERE clientid = ? AND deleted = 0', [$this->clientId]), $this->db->fetchCol("SELECT sendaddress FROM mailbox WHERE clientid = ? AND deleted = 0 AND sendaddress <> ''", [$this->clientId])));
		if (!array_diff($addresses, $own)) return 'internal';
		try { $links = new Mail_Service_Links($this->db); } catch (RuntimeException $exception) { return null; }
		$matches = $links->matches(array_fill_keys($addresses, 'to'));
		$found = null;
		foreach ($addresses as $address) {
			$contacts = array_values(array_unique(array_map(static fn(array $row) => (int)$row['contact'], $matches[$address] ?? [])));
			if (count($contacts) !== 1) return null;
			$roles = $this->db->fetchCol('SELECT role FROM contactrole WHERE clientid = ? AND parentid = ? AND deleted = 0', [$links->owner('contact'), $contacts[0]]);
			$customer = (bool)array_intersect($roles, ['customer', 'prospect']);
			$supplier = in_array('supplier', $roles, true);
			$role = $supplier && !$customer ? 'supplier' : ($customer && !$supplier ? 'customer' : null);
			if ($role === null || ($found !== null && $found !== $role)) return null;
			$found = $role;
		}
		return $found;
	}

	// The values of waiting after a reply, for an editor of the matter: a counterpart and a follow-up day from today on.
	private function waiting(array $message, string $waitingon, string $day): array
	{
		if (!$this->editor($message)) throw new RuntimeException('MAIL_DENIED', 403);
		if (!in_array($waitingon, self::WAITING, true)) throw new RuntimeException('MAIL_FOLLOW_WAITINGON', 404);
		return ['need' => 'waiting', 'waitingon' => $waitingon, 'followup' => $this->day($day, true)];
	}

	/**
	 * Stores values of the matter (userid 0, bound to $revision) or of a private reminder (its user, without revision) with
	 * one history entry per action. @return bool false when nothing changed
	 */
	private function store(array $message, int $owner, array $values, ?int $revision, array $logs): bool
	{
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT id, revision, need, waitingon, deadlineset, deadline, followup FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid = ? FOR UPDATE',
				[$this->clientId, (int)$message['id'], $owner]) ?: null;
			if ($revision !== null && (int)($row['revision'] ?? 0) !== $revision) throw new RuntimeException('MAIL_FOLLOW_CONFLICT', 409);
			$stamp = ['changedby' => $this->userId, 'changed' => gmdate('Y-m-d H:i:s')];
			if ($row) {
				if (array_intersect_assoc(array_map('strval', $values), array_map('strval', array_intersect_key($row, $values))) == array_map('strval', $values)) { $this->db->commit(); return false; }
				$this->db->update('mailfollow', $values + $stamp + ['revision' => new Zend_Db_Expr('revision + 1')], ['id = ?' => (int)$row['id']]);
			} else {
				try {
					$this->db->insert('mailfollow', $values + $stamp + ['clientid' => $this->clientId, 'mailboxid' => (int)$message['mailboxid'], 'mailmessageid' => (int)$message['id'], 'userid' => $owner, 'revision' => 1]);
				} catch (Zend_Db_Statement_Exception $exception) { throw new RuntimeException('MAIL_FOLLOW_CONFLICT', 409); }
			}
			foreach ($logs as $action => $value) $this->log($message, $owner, $action, $value);
			$this->db->commit();
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
		return true;
	}

	/** Records a change of a message's matter or processing state (fixed codes only) for its history. */
	public function log(array $message, int $owner, string $action, ?string $value): void
	{
		$this->db->insert('mailfollowlog', ['clientid' => $this->clientId, 'mailboxid' => (int)$message['mailboxid'], 'mailmessageid' => (int)$message['id'], 'userid' => $owner,
			'actor' => $this->userId, 'action' => $action, 'value' => $value, 'created' => gmdate('Y-m-d H:i:s')]);
	}

	// The owner of a personal mailbox, or an active member with the edit permission of a shared one.
	private function editor(array $message): bool
	{
		if ($message['mailboxtype'] === 'shared') return (bool)$message['canwork'];
		return (bool)$this->db->fetchOne("SELECT 1 FROM mailbox WHERE clientid = ? AND id = ? AND owneruserid = ? AND type = 'personal' AND deleted = 0", [$this->clientId, (int)$message['mailboxid'], $this->userId]);
	}

	private function need(string $value, string $waitingon): array
	{
		if ($value === 'auto') return ['need' => null, 'waitingon' => null];
		if (!in_array($value, self::NEEDS, true) || ($value === 'waiting') !== in_array($waitingon, self::WAITING, true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return ['need' => $value, 'waitingon' => $value === 'waiting' ? $waitingon : null];
	}

	// A follow-up day: tomorrow, the Monday of next week, a day from today on, or none.
	private function followup(string $value): ?string
	{
		return match ($value) {
			'none' => null,
			'tomorrow' => $this->today()->modify('+1 day')->format('Y-m-d'),
			'week' => $this->today()->modify('monday next week')->format('Y-m-d'),
			default => $this->day($value, true),
		};
	}

	// A day as Y-m-d within two years; a follow-up not before today.
	private function day(string $value, bool $future): string
	{
		$day = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->zone);
		$today = $this->today();
		if (!$day || $day->format('Y-m-d') !== $value || $day > $today->modify('+2 years') || $day < ($future ? $today : $today->modify('-2 years'))) throw new RuntimeException('MAIL_FOLLOW_DATE', 404);
		return $value;
	}
}
