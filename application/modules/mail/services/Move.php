<?php

/**
 * Moves messages of one mailbox into another folder of the same account on its IMAP server (E4.3): archive, junk, trash
 * and back to the INBOX, only on an explicit request of a user (Mail_Model_Inbox::moveStart()). A request is a job with a
 * fixed list of messages and the server locations they had when the user decided; messages that arrive or change later
 * are never added. Jobs run under the lock of the mailbox's synchronization (Mail_Service_Sync::lock()): right away when
 * it is free (now()), otherwise in the next run of the worker (run() from Mail_Service_Sync::run()).
 *
 * The only write is UID MOVE (RFC 6851) of listed UIDs of the opened folder: never a copy followed by a deletion, never
 * EXPUNGE, never a folder created. A message counts as moved only when the server reported its new location (COPYUID,
 * RFC 4315) or it was found in the target with the same content afterwards. It keeps its identity (id, attachments, ERP
 * links, work state, AI result, sending history) and only takes the new server location, so the synchronization finds it
 * known there: neither the move nor a move back is a new arrival or a new AI check.
 *
 * Item states: pending, sent (the command left this side without a reliable answer: source and target are compared before
 * anything else, never sent again blindly), moved, remaining (not moved; reason) and unclear (neither in the source nor
 * provably in the target: another client moved or deleted it; the synchronization follows it).
 */
final class Mail_Service_Move
{
	// Target roles: standard folders of the account (Mail_Service_Folders::ROLES) and the INBOX for a move back.
	public const TARGETS = ['archive', 'junk', 'trash', 'inbox'];
	// Messages per job; larger lists are narrowed first.
	public const MAX = 5000;
	// A job not executed within this time ends without moving: the user decides again on the current list.
	public const EXPIRY = 3600;
	// Run time of an execution in a web request.
	public const NOW = 25;
	// UIDs per command, and messages with the same Message-ID compared at most when a location is searched in the target.
	private const CHUNK = 200;
	private const CANDIDATES = 10;

	private Zend_Db_Adapter_Abstract $db;

	public function __construct(Zend_Db_Adapter_Abstract $db) { $this->db = $db; }

	/**
	 * Whether a user may move messages of the mailbox on the server: the active owner of a personal mailbox, or an active
	 * member of a shared one with the explicit move permission (mailboxuser.canmove); reading, working together, sending and
	 * AI hints never imply it. Checked when a job is requested and again when it is executed.
	 */
	public static function allowed(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId, int $userId): bool
	{
		return (bool)$db->fetchOne('SELECT 1 FROM mailbox b JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id AND mu.userid = ?'
			. ' JOIN user u ON u.id = mu.userid AND u.clientid = b.clientid AND u.activated = 1 AND u.deleted = 0'
			. " WHERE b.clientid = ? AND b.id = ? AND b.deleted = 0 AND b.imaphost IS NOT NULL AND (b.type = 'personal' AND b.owneruserid = mu.userid OR b.type = 'shared' AND mu.canmove = 1)",
			[$userId, $clientId, $mailboxId]);
	}

	/**
	 * Target folders of a mailbox by role: the INBOX and the one listed folder per standard role that can be opened.
	 * A role the account has no (unique) folder for is missing: nothing is created.
	 * @return array<string, array{name: string, role: string, specialuse: int}>
	 */
	public static function targets(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId): array
	{
		$found = [];
		foreach ($db->fetchAll("SELECT name, role, specialuse FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND role IN ('inbox', 'archive', 'junk', 'trash') AND selectable = 1 AND serverremoved IS NULL ORDER BY id",
			[$clientId, $mailboxId]) as $folder) {
			$role = $folder['name'] === Mail_Service_Folders::INBOX ? 'inbox' : $folder['role'];
			if ($role === 'inbox' && $folder['name'] !== Mail_Service_Folders::INBOX) continue;
			$found[$role][] = ['name' => $folder['name'], 'role' => $role, 'specialuse' => (int)$folder['specialuse']];
		}
		// Two or more folders of one role leave the choice to nobody.
		return array_map(static fn(array $folders) => $folders[0], array_filter($found, static fn(array $folders) => count($folders) === 1));
	}

	/** Ends jobs that waited longer than EXPIRY without being executed; their messages stay where they are. */
	public static function expire(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId): void
	{
		$old = array_map('intval', $db->fetchCol("SELECT id FROM mailmove WHERE clientid = ? AND mailboxid = ? AND state = 'queued' AND created < ?", [$clientId, $mailboxId, gmdate('Y-m-d H:i:s', time() - self::EXPIRY)]));
		foreach ($old as $id) {
			$db->query("UPDATE mailmoveitem SET state = 'remaining', reason = 'expired' WHERE moveid = ? AND state = 'pending'", [$id]);
			// Messages whose command left without an answer are still compared by the next execution.
			if (!$db->fetchOne("SELECT 1 FROM mailmoveitem WHERE moveid = ? AND state = 'sent' LIMIT 1", [$id])) $db->query("UPDATE mailmove SET state = 'done', finished = ? WHERE id = ? AND state = 'queued'", [gmdate('Y-m-d H:i:s'), $id]);
		}
	}

	/**
	 * Executes the waiting jobs of a mailbox in the web request that created one, when no retrieval holds the mailbox:
	 * true when it could run, false when the jobs wait for the worker. A connection failure before a command leaves them
	 * waiting; one during a command leaves its messages to be compared first.
	 */
	public static function now(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId): bool
	{
		$lock = Mail_Service_Sync::lock($clientId, $mailboxId);
		if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) return false;
		try {
			$mailbox = $db->fetchRow('SELECT * FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0 AND imaphost IS NOT NULL', [$clientId, $mailboxId]);
			if (!$mailbox) return false;
			$deadline = microtime(true) + self::NOW;
			try {
				$password = Mail_Service_Account::password($db, $mailbox);
				$imap = DEEC_Mail_Imap::open((string)$mailbox['imaphost'], (int)$mailbox['imapport'], (string)$mailbox['imapsecurity'], ['deadline' => $deadline]);
				try {
					$imap->login((string)$mailbox['imapuser'], $password);
					unset($password);
					(new self($db))->run($imap, $mailbox, $deadline);
					$imap->logout();
				} finally { unset($imap); }
			} catch (DEEC_Mail_ImapException | DomainException $exception) {
				return false;
			}
			return true;
		} finally {
			$db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
		}
	}

	/**
	 * Waiting jobs of the mailbox, oldest first, over an open connection; the caller holds the mailbox lock. Returns the
	 * messages moved, left and unclear in this run.
	 * @return array{moved: int, remaining: int, unclear: int}
	 */
	public function run(DEEC_Mail_Imap $imap, array $mailbox, float $deadline): array
	{
		$clientId = (int)$mailbox['clientid'];
		self::expire($this->db, $clientId, (int)$mailbox['id']);
		$jobs = $this->db->fetchAll("SELECT * FROM mailmove WHERE clientid = ? AND mailboxid = ? AND state = 'queued' ORDER BY id", [$clientId, (int)$mailbox['id']]);
		$count = fn() => $jobs ? array_map('intval', $this->db->fetchPairs('SELECT state, COUNT(*) FROM mailmoveitem WHERE moveid IN (' . implode(',', array_map('intval', array_column($jobs, 'id'))) . ') GROUP BY state')) : [];
		$before = $count();
		foreach ($jobs as $job) {
			if (microtime(true) > $deadline - 10) break;
			$this->job($imap, $mailbox, $job, $deadline);
		}
		$after = $count();
		return array_combine(['moved', 'remaining', 'unclear'], array_map(static fn($state) => ($after[$state] ?? 0) - ($before[$state] ?? 0), ['moved', 'remaining', 'unclear']));
	}

	private function job(DEEC_Mail_Imap $imap, array $mailbox, array $job, float $deadline): void
	{
		$id = (int)$job['id'];
		// Messages of an earlier attempt whose command got no answer: compared before anything is sent again.
		$sent = $this->items($id, 'sent');
		if ($sent) $this->reconcile($imap, $mailbox, $job, $sent, $deadline);
		foreach (array_chunk(array_keys($this->items($id, 'pending')), self::CHUNK) as $ids) {
			if (microtime(true) > $deadline - 10) break;
			// Before every command: the right, the server's support, the target, the source opened for writing, and only
			// messages still where the user saw them. A refusal leaves all messages of the job not moved yet.
			$state = $this->ready($imap, $mailbox, $job);
			if ($state === null) break;
			$batch = $this->unchanged($job, array_intersect_key($this->items($id, 'pending'), array_flip($ids)), $state['uidvalidity']);
			if ($batch) $this->move($imap, $mailbox, $job, $batch, $deadline);
		}
		$this->finish($id);
	}

	/**
	 * Opens the source folder for writing when the job may still run: the user's right, MOVE on the server and the target
	 * listed. Otherwise, and when the source cannot be opened for writing, the messages not sent yet stay with the reason.
	 * @return array{uidvalidity: int, writable: bool}|null the opened source
	 */
	private function ready(DEEC_Mail_Imap $imap, array $mailbox, array $job): ?array
	{
		$clientId = (int)$mailbox['clientid'];
		$state = null;
		$reason = match (true) {
			!self::allowed($this->db, $clientId, (int)$mailbox['id'], (int)$job['userid']) => 'denied',
			!$imap->canMove() => 'unsupported',
			!$this->db->fetchOne('SELECT 1 FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND name = ? AND selectable = 1 AND serverremoved IS NULL', [$clientId, (int)$mailbox['id'], $job['target']]) => 'target',
			default => null };
		if ($reason === null) {
			try {
				$state = $imap->select((string)$job['folder']);
				if (!$state['writable']) $reason = 'readonly';
			} catch (DEEC_Mail_ImapException $exception) {
				if ($exception->category() !== 'folder') throw $exception;
				$reason = 'source';
			}
		}
		if ($reason === null) return $state;
		$pending = $this->items((int)$job['id'], 'pending');
		if ($pending) $this->settle($pending, 'remaining', $reason);
		return null;
	}

	/**
	 * Messages of the batch still at the location the user saw: the folder of the job with the UIDVALIDITY of the folder
	 * just opened and the UID the item holds, on the server and not marked important or kept since the request; the others stay
	 * with the reason changed. Of these, a message people took up since the request (protected()) stays with the reason
	 * protected, except on a move back.
	 */
	private function unchanged(array $job, array $batch, int $validity): array
	{
		$current = array_flip(array_map('intval', $this->db->fetchCol('SELECT m.id FROM mailmessage m JOIN mailmoveitem i ON i.moveid = ? AND i.mailmessageid = m.id'
			. ' WHERE m.clientid = ? AND m.id IN (' . implode(',', array_map('intval', array_keys($batch))) . ') AND m.folder = ? AND m.uidvalidity = ? AND i.uidvalidity = m.uidvalidity AND i.uid = m.uid'
			. " AND m.serverremoved IS NULL AND m.serverdeleted IS NULL AND NOT (COALESCE(m.mark, '') IN ('important', 'keep') AND m.marked >= ?)", [(int)$job['id'], (int)$job['clientid'], $job['folder'], $validity, $job['created']])));
		$changed = array_diff_key($batch, $current);
		if ($changed) $this->settle($changed, 'remaining', 'changed');
		$batch = array_diff_key($batch, $changed);
		$protected = $batch && $job['restoreof'] === null ? array_intersect_key($batch, array_flip($this->protected($job, array_keys($batch)))) : [];
		if ($protected) $this->settle($protected, 'remaining', 'protected');
		return array_diff_key($batch, $protected);
	}

	/**
	 * Messages people took up after the request, checked before every command: taken, handed over, released or reopened in a
	 * shared mailbox, assigned to an ERP record, or given a need, a confirmed deadline or a follow-up (the team's matter or
	 * the requesting user's reminder), also in the conversation it replies in; and those an AI check finished since found
	 * to be kept (the holds of Mail_Model_Inbox::holds(): business, urgent, a reply asked for, a deadline that is not one of
	 * advertising). What held
	 * before the request was the user's own choice and does not count. @return list<int>
	 */
	private function protected(array $job, array $ids): array
	{
		$since = $job['created'];
		$business = $this->db->quoteInto('a.category IN (?)', array_values(array_diff(Mail_Model_Inbox::KEEP_CATEGORIES, ['Unklar'])));
		return array_map('intval', $this->db->fetchCol('SELECT m.id FROM mailmessage m WHERE m.clientid = ? AND m.id IN (' . implode(',', array_map('intval', $ids)) . ')'
			. " AND (m.workchanged >= ? AND m.workstate IN ('progress', 'open')"
			. ' OR EXISTS (SELECT 1 FROM mailmessagelink l WHERE l.clientid = m.clientid AND l.mailmessageid = m.id AND l.created >= ?)'
			. ' OR EXISTS (SELECT 1 FROM mailfollow f WHERE f.clientid = m.clientid AND f.mailmessageid = m.id AND f.userid IN (0, ?) AND f.changed >= ?'
			. ' AND (f.need IS NOT NULL OR f.deadlineset = 1 AND f.deadline IS NOT NULL OR f.followup IS NOT NULL))'
			// Assigned since, or given a matter, in the conversation the message replies in (Mail_Model_Inbox::conversation()).
			. ' OR COALESCE(m.inreplyto, m.threadreferences) IS NOT NULL AND EXISTS (SELECT 1 FROM mailmessage cm WHERE cm.clientid = m.clientid AND cm.mailboxid = m.mailboxid'
			. ' AND cm.messageid IN ' . Mail_Model_Inbox::referenced('m') . ' AND (EXISTS (SELECT 1 FROM mailmessagelink cl WHERE cl.clientid = cm.clientid AND cl.mailmessageid = cm.id AND cl.created >= ?)'
			. ' OR EXISTS (SELECT 1 FROM mailfollow cf WHERE cf.clientid = cm.clientid AND cf.mailmessageid = cm.id AND cf.userid IN (0, ?) AND cf.changed >= ?'
			. ' AND (cf.need IS NOT NULL OR cf.deadlineset = 1 AND cf.deadline IS NOT NULL OR cf.followup IS NOT NULL))))'
			// Advertising the AI asks nothing for keeps no deadline (Mail_Model_Inbox::advert()): a doubt, which the request decided.
			. " OR EXISTS (SELECT 1 FROM mailai a WHERE a.clientid = m.clientid AND a.mailmessageid = m.id AND a.checked >= ? AND (a.priority = 'dringend' OR a.reply = 'ja' OR $business"
			. " OR a.deadline <> '' AND NOT (a.category = 'Werbung' AND a.reply IN ('nein', 'unklar') AND a.priority IN ('normal', 'unklar')))))",
			[(int)$job['clientid'], $since, $since, (int)$job['userid'], $since, $since, (int)$job['userid'], $since, $since]));
	}

	/** Items of a job in one state, by message id. */
	private function items(int $moveId, string $state): array
	{
		return array_column($this->db->fetchAll('SELECT * FROM mailmoveitem WHERE moveid = ? AND state = ? ORDER BY mailmessageid', [$moveId, $state]), null, 'mailmessageid');
	}

	private function settle(array $items, string $state, ?string $reason = null): void
	{
		foreach (array_chunk(array_keys($items), 500) as $ids) {
			$this->db->query('UPDATE mailmoveitem SET state = ?, reason = ? WHERE moveid = ? AND mailmessageid IN (' . implode(',', array_map('intval', $ids)) . ')',
				[$state, $reason, (int)reset($items)['moveid']]);
		}
	}

	private function finish(int $moveId): void
	{
		if (!$this->db->fetchOne("SELECT 1 FROM mailmoveitem WHERE moveid = ? AND state IN ('pending', 'sent') LIMIT 1", [$moveId]))
			$this->db->query("UPDATE mailmove SET state = 'done', finished = ? WHERE id = ? AND state = 'queued'", [gmdate('Y-m-d H:i:s'), $moveId]);
	}

	/**
	 * One command for a batch of the opened source folder. The messages count as sent before the command leaves, so an
	 * interrupted run compares them instead of sending them again. Locations the server reports are taken over; the rest
	 * is compared with source and target.
	 */
	private function move(DEEC_Mail_Imap $imap, array $mailbox, array $job, array $batch, float $deadline): void
	{
		$this->settle($batch, 'sent');
		$uids = array_map(static fn($item) => (int)$item['uid'], array_values($batch));
		sort($uids);
		$result = $imap->move($uids, (string)$job['target']);
		$open = $batch;
		if ($result !== null && $result['uidvalidity'] !== null) {
			foreach ($batch as $messageId => $item) {
				$target = $result['uids'][(int)$item['uid']] ?? null;
				if ($target !== null && $this->relocate($mailbox, $job, $item, $result['uidvalidity'], $target)) unset($open[$messageId]);
			}
		}
		if ($open) $this->reconcile($imap, $mailbox, $job, $open, $deadline);
	}

	/**
	 * Compares messages whose outcome is not known with the server: still in the source folder (same UIDVALIDITY and UID)
	 * means not moved; otherwise the target is searched by Message-ID and the content decides. Nothing is sent.
	 */
	private function reconcile(DEEC_Mail_Imap $imap, array $mailbox, array $job, array $items, float $deadline): void
	{
		try {
			$state = $imap->examine((string)$job['folder']);
			$present = $state['uidvalidity'] === (int)reset($items)['uidvalidity'] ? $imap->metadata(array_values(array_map(static fn($item) => (int)$item['uid'], $items))) : [];
		} catch (DEEC_Mail_ImapException $exception) {
			if ($exception->category() !== 'folder') throw $exception;
			$state = null;
			$present = [];
		}
		$stayed = $state === null ? [] : array_filter($items, static fn($item) => isset($present[(int)$item['uid']]));
		$this->settle($stayed, 'remaining', 'refused');
		$left = array_diff_key($items, $stayed);
		if (!$left) return;
		try {
			$target = $imap->examine((string)$job['target']);
		} catch (DEEC_Mail_ImapException $exception) {
			if ($exception->category() !== 'folder') throw $exception;
			// Without the source location the message is no longer at the place the user saw; without a target nothing proves where it is.
			$this->settle($left, $state === null ? 'remaining' : 'unclear', $state === null ? 'source' : 'gone');
			return;
		}
		$messages = array_column($this->db->fetchAll('SELECT id, messageid, rawsha256 FROM mailmessage WHERE clientid = ? AND id IN (' . implode(',', array_map('intval', array_keys($left))) . ')', [(int)$mailbox['clientid']]), null, 'id');
		$unclear = [];
		foreach ($left as $messageId => $item) {
			// Out of time: what was found stays; messages not compared yet stay sent and are compared by the next run.
			if (microtime(true) > $deadline - 5) break;
			$uid = $this->find($imap, $mailbox, (string)$job['target'], $target['uidvalidity'], $messages[$messageId] ?? null);
			if ($uid === null || !$this->relocate($mailbox, $job, $item, $target['uidvalidity'], $uid)) $unclear[$messageId] = $item;
		}
		if ($unclear) $this->settle($unclear, 'unclear', 'gone');
	}

	// The UID of the one message in the opened target with this Message-ID and exactly this content that no other local
	// message holds; null when there is none or more than one.
	private function find(DEEC_Mail_Imap $imap, array $mailbox, string $target, int $validity, ?array $message): ?int
	{
		if (!$message || !preg_match('/^' . DEEC_Mail_Imap::MESSAGE_ID . '$/D', (string)$message['messageid'])) return null;
		$uids = $imap->messageId((string)$message['messageid']);
		if (!$uids || count($uids) > self::CANDIDATES) return null;
		$taken = array_flip(array_map('intval', $this->db->fetchCol('SELECT uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND uid IN (' . implode(',', $uids) . ')',
			[(int)$mailbox['clientid'], (int)$mailbox['id'], $target, $validity])));
		$same = [];
		foreach ($uids as $uid) {
			if (isset($taken[$uid])) continue;
			if (hash_equals((string)$message['rawsha256'], hash('sha256', $imap->body($uid)))) $same[] = $uid;
		}
		return count($same) === 1 ? $same[0] : null;
	}

	/**
	 * Gives the local message its new server location, unless another message holds it already. Read state changes
	 * waiting for the old location are dropped, as for a move found by the synchronization.
	 */
	private function relocate(array $mailbox, array $job, array $item, int $validity, int $uid): bool
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$messageId = (int)$item['mailmessageid'];
		$key = Mail_Service_Import::sourceKey('', ['type' => 'imap', 'folder' => (string)$job['target'], 'uidvalidity' => $validity, 'uid' => $uid]);
		$this->db->beginTransaction();
		try {
			$holder = $this->db->fetchOne('SELECT mailmessageid FROM mailmessagesource WHERE clientid = ? AND mailboxid = ? AND sourcekey = ? FOR UPDATE', [$clientId, $mailboxId, $key]);
			$other = $this->db->fetchOne('SELECT id FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND uid = ? AND id <> ? LIMIT 1', [$clientId, $mailboxId, $job['target'], $validity, $uid, $messageId]);
			if (($holder !== false && (int)$holder !== $messageId) || $other !== false) { $this->db->rollBack(); return false; }
			if ($holder === false) $this->db->insert('mailmessagesource', ['clientid' => $clientId, 'mailboxid' => $mailboxId, 'sourcekey' => $key, 'mailmessageid' => $messageId, 'created' => gmdate('Y-m-d H:i:s')]);
			$this->db->update('mailmessage', ['folder' => $job['target'], 'uidvalidity' => $validity, 'uid' => $uid, 'serverremoved' => null, 'serverdeleted' => null], ['clientid = ?' => $clientId, 'id = ?' => $messageId, 'mailboxid = ?' => $mailboxId]);
			$this->db->query('UPDATE mailmessageuser SET serverstate = NULL, serverattempts = 0 WHERE clientid = ? AND mailmessageid = ? AND serverstate IS NOT NULL', [$clientId, $messageId]);
			$this->db->update('mailmoveitem', ['state' => 'moved', 'reason' => null, 'targetvalidity' => $validity, 'targetuid' => $uid], ['moveid = ?' => (int)$item['moveid'], 'mailmessageid = ?' => $messageId]);
			$this->db->commit();
			return true;
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}
}
