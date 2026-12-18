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
		$owner = $private ? $this->userId : 0;
		$this->db->beginTransaction();
		try {
			$row = $this->db->fetchRow('SELECT id, revision, need, waitingon, deadlineset, deadline, followup FROM mailfollow WHERE clientid = ? AND mailmessageid = ? AND userid = ? FOR UPDATE',
				[$this->clientId, (int)$message['id'], $owner]) ?: null;
			// The private reminder needs no revision: only its user changes it.
			if (!$private && (int)($row['revision'] ?? 0) !== $revision) throw new RuntimeException('MAIL_FOLLOW_CONFLICT', 409);
			$stamp = ['changedby' => $this->userId, 'changed' => gmdate('Y-m-d H:i:s')];
			if ($row) {
				if (array_intersect_assoc(array_map('strval', $values), array_map('strval', array_intersect_key($row, $values))) == array_map('strval', $values)) { $this->db->commit(); return 'follow_unchanged'; }
				$this->db->update('mailfollow', $values + $stamp + ['revision' => new Zend_Db_Expr('revision + 1')], ['id = ?' => (int)$row['id']]);
			} else {
				try {
					$this->db->insert('mailfollow', $values + $stamp + ['clientid' => $this->clientId, 'mailboxid' => (int)$message['mailboxid'], 'mailmessageid' => (int)$message['id'], 'userid' => $owner, 'revision' => 1]);
				} catch (Zend_Db_Statement_Exception $exception) { throw new RuntimeException('MAIL_FOLLOW_CONFLICT', 409); }
			}
			$this->log($message, $owner, $op, match ($op) {
				'need' => $values['need'] === null ? 'auto' : $values['need'] . ($values['waitingon'] !== null ? '.' . $values['waitingon'] : ''),
				'deadline' => $values['deadlineset'] ? ($values['deadline'] ?? 'none') : 'auto',
				'followup' => $values['followup'] ?? 'none',
			});
			$this->db->commit();
		} catch (Throwable $exception) {
			if ($this->db->getConnection()->inTransaction()) $this->db->rollBack();
			throw $exception;
		}
		return 'follow_' . $op;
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
