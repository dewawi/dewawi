<?php

// Synchronization of the INBOX of one IMAP mailbox into the local inbox. Messages are only read; in personal mailboxes the
// read state is also kept in step with the server (read state changes of the owner are written as \Seen, changes made
// elsewhere are adopted). Shared mailboxes keep an individual read state per member and never change the server.
// Identity: tenant + mailbox + server location (folder, UIDVALIDITY, UID). Each server copy maps to at most one
// local message and vice versa; content checksums alone never merge two messages.
class Mail_Service_Sync
{
	public const FOLDER = 'INBOX';
	public const MAX_MESSAGES = 200;
	public const MAX_BYTES = 209715200;
	// Regular retrieval of a healthy, complete mailbox; the worker is started every minute.
	public const INTERVAL = 60;
	// First wait after a transient error, doubled per failure up to MAX_BACKOFF.
	public const RETRY = 300;
	public const MAX_BACKOFF = 21600;
	// A complete comparison of all server UIDs at least this often; in between only new server copies are fetched.
	public const FULL_CHECK = 3600;
	// Run time of one worker start, independent of INTERVAL (overlapping starts end without work); per mailbox a regular
	// slice, and a shorter one while a mailbox is still importing so it cannot hold back the others for long.
	public const RUNTIME = 270;
	public const SLICE = 120;
	public const IMPORT_SLICE = 45;
	private const CHUNK = 500;
	// Read state changes written per run, and failed attempts after which the server counts as refusing a change.
	public const FLAG_LIMIT = 5000;
	public const FLAG_ATTEMPTS = 3;
	// Pending server copies of the same size whose content is compared before linking; more counts as ambiguous.
	private const MAX_TWINS = 20;

	private Zend_Db_Adapter_Abstract $db;
	private array $limits;
	// Per folder run: pending server UIDs, their metadata (loaded once when needed) and content hashes.
	private array $server = [];

	/** @param array{messages?: int, bytes?: int} $limits */
	public function __construct(Zend_Db_Adapter_Abstract $db, array $limits = [])
	{
		$this->db = $db;
		$this->limits = $limits + ['messages' => self::MAX_MESSAGES, 'bytes' => self::MAX_BYTES];
	}

	/**
	 * Mailboxes due for a run across the installation, in processing order: requested retrievals, then regular ones, then
	 * mailboxes still importing, each longest waiting first. Tenant scoping is applied per mailbox.
	 * @param list<int> $exclude @return list<array{id: int, clientid: int, importing: bool}>
	 */
	public function due(int $limit = 100, array $exclude = []): array
	{
		return array_map(static fn($row) => ['id' => (int)$row['id'], 'clientid' => (int)$row['clientid'], 'importing' => (bool)$row['importing']], $this->db->fetchAll(
			'SELECT id, clientid, (syncstatus <=> \'importing\' OR lastsuccess IS NULL) AS importing FROM mailbox'
			. ' WHERE deleted = 0 AND syncenabled = 1 AND syncblocked = 0 AND imaphost IS NOT NULL AND (syncrequested IS NOT NULL OR nextattempt IS NULL OR nextattempt <= ?)'
			. ($exclude ? ' AND id NOT IN (' . implode(',', array_map('intval', $exclude)) . ')' : '')
			. ' ORDER BY syncrequested IS NULL, importing, nextattempt IS NOT NULL, nextattempt, id LIMIT ' . max(1, $limit), [gmdate('Y-m-d H:i:s')]));
	}

	// Named database lock held by a run and by account changes of the mailbox (Mail_Service_Mailbox::save()).
	public static function lock(int $clientId, int $mailboxId): string { return 'dewawi-mail-sync-' . $clientId . '-' . $mailboxId; }

	/** Runs one mailbox; returns identifiers, counters and a status code only. */
	public function run(int $clientId, int $mailboxId, float $deadline): array
	{
		$result = ['mailbox' => $mailboxId, 'client' => $clientId, 'status' => 'busy', 'imported' => 0, 'linked' => 0, 'skipped' => 0, 'removed' => 0, 'ambiguous' => 0, 'pending' => 0,
			'written' => 0, 'refused' => 0, 'cancelled' => 0, 'adopted' => 0];
		$lock = self::lock($clientId, $mailboxId);
		if ((int)$this->db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) return $result;
		try {
			$mailbox = $this->db->fetchRow('SELECT * FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0 AND syncenabled = 1 AND syncblocked = 0 AND imaphost IS NOT NULL', [$clientId, $mailboxId]);
			if (!$mailbox) return ['status' => 'inactive'] + $result;
			$attempt = gmdate('Y-m-d H:i:s');
			$this->db->update('mailbox', ['lastattempt' => $attempt], ['clientid = ?' => $clientId, 'id = ?' => $mailboxId]);
			try {
				$this->owner($mailbox);
				$password = Mail_Service_Account::password($this->db, $mailbox);
				$imap = DEEC_Mail_Imap::open((string)$mailbox['imaphost'], (int)$mailbox['imapport'], (string)$mailbox['imapsecurity'], ['deadline' => $deadline]);
				try {
					$imap->login((string)$mailbox['imapuser'], $password);
					unset($password);
					// The INBOX is opened for writing only while the owner of a personal mailbox has changes to write.
					$personal = $mailbox['type'] === 'personal';
					$changes = $personal ? $this->changes($mailbox) : [];
					$state = $changes ? $imap->select() : $imap->examine();
					if ($changes) $result = $this->write($imap, $mailbox, $state, $changes, $deadline) + $result;
					// A requested retrieval (also after account changes) always compares completely.
					$result = $this->folder($imap, $mailbox, $state, $deadline, $mailbox['syncrequested'] !== null) + $result;
					if ($personal && microtime(true) < $deadline - 10) $result['adopted'] = $this->adopt($imap, $mailbox, $state);
					$imap->logout();
				} finally { unset($imap); }
				$status = $result['pending'] > 0 ? 'importing' : 'ok';
				$this->finish($mailbox, $status, false, $attempt);
			} catch (DEEC_Mail_ImapException $exception) {
				$status = $exception->category();
				$this->finish($mailbox, $status, $exception->permanent(), $attempt);
			} catch (DomainException $exception) {
				// Owner, credential and authorization problems need a person; no automatic retry.
				$status = $exception->getMessage();
				$this->finish($mailbox, $status, true, $attempt);
			} catch (RuntimeException $exception) {
				$status = 'storage';
				$this->finish($mailbox, $status, false, $attempt);
			}
			return ['status' => $status] + $result;
		} finally {
			$this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
		}
	}

	private function owner(array $mailbox): void
	{
		if ($mailbox['type'] !== 'personal') return;
		if (!$this->db->fetchOne('SELECT id FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [(int)$mailbox['owneruserid'], (int)$mailbox['clientid']])) throw new DomainException('owner_inactive');
	}

	private function finish(array $mailbox, string $status, bool $blocked, string $attempt): void
	{
		$now = time();
		$success = in_array($status, ['ok', 'importing'], true);
		$failures = $success ? 0 : min(65535, (int)$mailbox['failures'] + 1);
		// Continue an initial import in the next slice; back off transient errors from 5 minutes up to 6 hours.
		$delay = $success ? ($status === 'importing' ? 0 : self::INTERVAL) : min(self::MAX_BACKOFF, self::RETRY * 2 ** min(7, $failures - 1));
		$values = ['syncstatus' => $status, 'failures' => $failures, 'syncblocked' => $blocked ? 1 : 0, 'nextattempt' => gmdate('Y-m-d H:i:s', $now + $delay)];
		if ($success) $values['lastsuccess'] = gmdate('Y-m-d H:i:s', $now);
		$where = ['clientid = ?' => (int)$mailbox['clientid'], 'id = ?' => (int)$mailbox['id']];
		$this->db->update('mailbox', $values, $where);
		// A retrieval requested while this one was running is kept for the next run.
		$this->db->update('mailbox', ['syncrequested' => null], $where + ['syncrequested <= ?' => $attempt]);
	}

	/**
	 * Retrieves new server copies of the INBOX. Between complete comparisons only the UIDs from the recorded `uidnext` on are
	 * searched; every doubt (other UIDVALIDITY, missing UIDNEXT, unfinished import, a server copy below `uidnext` that left,
	 * a requested retrieval or the periodic check) falls back to the complete comparison of all server UIDs.
	 */
	private function folder(DEEC_Mail_Imap $imap, array $mailbox, array $state, float $deadline, bool $complete): array
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$validity = $state['uidvalidity'];
		$select = static fn(Zend_Db_Adapter_Abstract $db) => $db->fetchRow('SELECT * FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND name = ?', [$clientId, $mailboxId, self::FOLDER]);
		if (!$folder = $select($this->db)) {
			$this->db->query('INSERT IGNORE INTO mailfolder (clientid, mailboxid, name, created) VALUES (?, ?, ?, ?)', [$clientId, $mailboxId, self::FOLDER, gmdate('Y-m-d H:i:s')]);
			$folder = $select($this->db);
		}
		$counts = ['imported' => 0, 'linked' => 0, 'skipped' => 0, 'removed' => 0, 'ambiguous' => 0];
		$arrivals = $complete ? null : $this->arrivals($imap, $folder, $state);
		if ($arrivals !== null) {
			// Only server copies from `uidnext` on can be new; every one below it is stored or skipped and still on the server.
			$from = (int)$folder['uidnext'];
			$server = $arrivals;
			if ($server) {
				$known = array_flip(array_map('intval', $this->db->fetchCol('SELECT uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND uid >= ? AND serverremoved IS NULL', [$clientId, $mailboxId, self::FOLDER, $validity, $from])));
				$skipped = array_map('intval', $this->db->fetchCol('SELECT uid FROM mailskip WHERE clientid = ? AND mailfolderid = ? AND uidvalidity = ? AND uid >= ?', [$clientId, (int)$folder['id'], $validity, $from]));
			} else {
				[$known, $skipped] = [[], []];
			}
		} else {
			$server = $imap->search();
			$serverSet = array_flip($server);
			// Copies that left this UIDVALIDITY first, so a message moved back to the INBOX is linked instead of duplicated.
			$counts['removed'] = $this->removed($clientId, $mailboxId, $validity, $serverSet, false);
			// Locally known locations of the current UIDVALIDITY: stored messages and skipped server copies.
			$known = array_flip(array_map('intval', $this->db->fetchCol('SELECT uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND serverremoved IS NULL', [$clientId, $mailboxId, self::FOLDER, $validity])));
			$skipped = array_map('intval', $this->db->fetchCol('SELECT uid FROM mailskip WHERE clientid = ? AND mailfolderid = ? AND uidvalidity = ?', [$clientId, (int)$folder['id'], $validity]));
		}
		$pending = array_values(array_filter(array_reverse($server), static fn($uid) => !isset($known[$uid])));
		$pending = array_values(array_diff($pending, $skipped));
		$this->server = ['imap' => $imap, 'pending' => $pending, 'meta' => null, 'sha256' => []];

		// Newest first, within message, byte and time budgets; the rest continues at the next run.
		$budget = ['messages' => $this->limits['messages'], 'bytes' => $this->limits['bytes']];
		$processed = [];
		foreach (array_chunk(array_slice($pending, 0, $this->limits['messages']), 100) as $batch) {
			$metadata = $imap->metadata($batch);
			foreach ($batch as $uid) {
				// Expunged in the meantime: no longer pending.
				if (!isset($metadata[$uid])) continue;
				$meta = $metadata[$uid];
				if ($budget['messages'] < 1 || microtime(true) > $deadline - 15) break 2;
				if ($meta['size'] > DEEC_Mail_Parser::MAX_SIZE) { $this->skip($folder, $validity, $uid, 'too_large', $meta['size']); $counts['skipped']++; $processed[] = $uid; continue; }
				if ($meta['size'] > $budget['bytes'] && $processed) break 2;
				$raw = $imap->body($uid);
				$budget['messages']--;
				$budget['bytes'] -= strlen($raw);
				$processed[] = $uid;
				$outcome = $this->store($mailbox, $validity, $uid, $raw, $meta);
				$counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
				if ($outcome === 'ambiguous') $counts['imported']++;
			}
		}
		$remaining = count(array_diff($pending, $processed));
		$now = gmdate('Y-m-d H:i:s');
		$values = ['uidvalidity' => $validity, 'pendingcount' => $remaining, 'lastsync' => $now, 'ambiguouscount' => (int)$folder['ambiguouscount'] + $counts['ambiguous']];
		// The recorded flag state belongs to the previous UIDVALIDITY.
		if ((int)$folder['uidvalidity'] !== $validity) $values['flagmodseq'] = null;
		if ($arrivals === null) {
			if ($remaining === 0) $counts['removed'] += $this->removed($clientId, $mailboxId, $validity, $serverSet, true);
			$this->db->query('DELETE FROM mailskip WHERE clientid = ? AND mailfolderid = ? AND uidvalidity <> ?', [$clientId, (int)$folder['id'], $validity]);
			foreach (array_chunk(array_values(array_diff($skipped, $server)), self::CHUNK) as $gone) {
				$this->db->query('DELETE FROM mailskip WHERE clientid = ? AND mailfolderid = ? AND uidvalidity = ? AND uid IN (' . implode(',', $gone) . ')', [$clientId, (int)$folder['id'], $validity]);
			}
			$values['servercount'] = count($server);
			if ($remaining === 0) $values['fullsync'] = $now;
		} else {
			$values['servercount'] = (int)$folder['servercount'] + count($server);
		}
		if ($arrivals === null || $counts['skipped']) $values['skippedcount'] = (int)$this->db->fetchOne('SELECT COUNT(*) FROM mailskip WHERE clientid = ? AND mailfolderid = ?', [$clientId, (int)$folder['id']]);
		// Every server copy seen is now stored or skipped: later ones can only get a UID from here on. The UIDNEXT of the
		// server may be lower than a copy seen after EXAMINE, which then counts as seen.
		$next = max((int)$state['uidnext'], $server ? max($server) + 1 : 1);
		$values['uidnext'] = $remaining === 0 && $next <= 4294967295 ? $next : null;
		$this->db->update('mailfolder', $values, ['clientid = ?' => $clientId, 'id = ?' => (int)$folder['id']]);
		return $counts + ['pending' => $remaining];
	}

	/**
	 * Server copies added since the last complete retrieval, or null when only a complete comparison is reliable. UIDNEXT
	 * alone proves nothing about copies that left; the message count does: no copy below `uidnext` may be missing.
	 * @return ?list<int>
	 */
	private function arrivals(DEEC_Mail_Imap $imap, array $folder, array $state): ?array
	{
		if ($folder['uidnext'] === null || $folder['fullsync'] === null || $state['uidnext'] === null || (int)$folder['uidvalidity'] !== $state['uidvalidity']
			|| (int)$folder['pendingcount'] !== 0 || $state['uidnext'] < (int)$folder['uidnext'] || strtotime($folder['fullsync'] . ' UTC') < time() - self::FULL_CHECK) return null;
		$from = (int)$folder['uidnext'];
		$uids = array_values(array_filter($imap->search($from), static fn($uid) => $uid >= $from));
		return $state['exists'] - count($uids) === (int)$folder['servercount'] ? $uids : null;
	}

	private function skip(array $folder, int $validity, int $uid, string $reason, ?int $size): void
	{
		$this->db->query('INSERT IGNORE INTO mailskip (clientid, mailfolderid, uidvalidity, uid, reason, size, created) VALUES (?, ?, ?, ?, ?, ?, ?)',
			[(int)$folder['clientid'], (int)$folder['id'], $validity, $uid, $reason, $size, gmdate('Y-m-d H:i:s')]);
	}

	/** @return string imported, linked, ambiguous (stored as a new message) or skipped */
	private function store(array $mailbox, int $validity, int $uid, string $raw, array $meta): string
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$source = ['type' => 'imap', 'folder' => self::FOLDER, 'uidvalidity' => $validity, 'uid' => $uid, 'internaldate' => $meta['internaldate'], 'seen' => $meta['seen']];
		$key = Mail_Service_Import::sourceKey('', $source);
		$sha256 = hash('sha256', $raw);
		// Link a local message without a current server location (an imported .eml file or a copy from an earlier
		// UIDVALIDITY) only when the match is unique on both sides: exactly one such candidate has the same content, size
		// and, for IMAP copies, arrival time, and no other server copy of the current UIDVALIDITY could be the same message.
		$candidates = $this->db->fetchAll('SELECT id, source, receivedutc FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND rawsha256 = ? AND rawsize = ?'
			. ' AND (uidvalidity IS NULL OR uidvalidity <> ? OR serverremoved IS NOT NULL) AND (folder IS NULL OR folder = ?)'
			. ' AND NOT EXISTS (SELECT 1 FROM mailmessagesource s WHERE s.clientid = mailmessage.clientid AND s.mailboxid = mailmessage.mailboxid AND s.sourcekey = ?)',
			[$clientId, $mailboxId, $sha256, strlen($raw), $validity, self::FOLDER, $key]);
		$date = $meta['internaldate'] ? $meta['internaldate']->format('Y-m-d H:i:s') : null;
		$candidates = array_values(array_filter($candidates, static fn($row) => $row['source'] !== 'imap' || $date === null || $row['receivedutc'] === $date));
		$ambiguous = count($candidates) > 1 || ($candidates && $this->twin($mailbox, $validity, $uid, $sha256, strlen($raw), $candidates[0]['source'] === 'imap' ? $date : null));
		if (count($candidates) === 1 && !$ambiguous) {
			$id = (int)$candidates[0]['id'];
			$this->db->beginTransaction();
			try {
				$this->db->insert('mailmessagesource', ['clientid' => $clientId, 'mailboxid' => $mailboxId, 'sourcekey' => $key, 'mailmessageid' => $id, 'created' => gmdate('Y-m-d H:i:s')]);
				$this->db->update('mailmessage', ['folder' => self::FOLDER, 'uidvalidity' => $validity, 'uid' => $uid, 'serverremoved' => null], ['clientid = ?' => $clientId, 'id = ?' => $id]);
				// A change made for the earlier location is never written to the new one.
				$this->cancel($clientId, [$id]);
				$this->db->commit();
			} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
			return 'linked';
		}
		try {
			$result = (new Mail_Service_Import($this->db, 0))->import($clientId, $mailboxId, $raw, $source);
		} catch (InvalidArgumentException $exception) {
			$folder = $this->db->fetchRow('SELECT id, clientid FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND name = ?', [$clientId, $mailboxId, self::FOLDER]);
			$reason = preg_match('/^MAIL_[A-Z_]{1,27}$/D', $exception->getMessage()) ? strtolower(substr($exception->getMessage(), 5)) : 'unreadable';
			$this->skip($folder, $validity, $uid, $reason, strlen($raw));
			return 'skipped';
		}
		return $ambiguous && $result['created'] ? 'ambiguous' : 'imported';
	}

	// Another server copy of the current UIDVALIDITY with the same content (and arrival time, if given): already stored,
	// or still pending in this or a later run. Pending copies of the same size are compared by content.
	private function twin(array $mailbox, int $validity, int $uid, string $sha256, int $size, ?string $date): bool
	{
		$sql = 'SELECT 1 FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND uid <> ? AND serverremoved IS NULL AND rawsha256 = ? AND rawsize = ?';
		$bind = [(int)$mailbox['clientid'], (int)$mailbox['id'], self::FOLDER, $validity, $uid, $sha256, $size];
		if ($date !== null) { $sql .= ' AND receivedutc = ?'; $bind[] = $date; }
		if ($this->db->fetchOne($sql . ' LIMIT 1', $bind)) return true;
		$imap = $this->server['imap'];
		if ($this->server['meta'] === null) {
			$this->server['meta'] = [];
			foreach (array_chunk($this->server['pending'], self::CHUNK) as $batch) $this->server['meta'] += $imap->metadata($batch);
		}
		$same = array_keys(array_filter($this->server['meta'], static fn($meta, $other) => $other !== $uid && $meta['size'] === $size
			&& ($date === null || ($meta['internaldate'] && $meta['internaldate']->format('Y-m-d H:i:s') === $date)), ARRAY_FILTER_USE_BOTH));
		if (count($same) > self::MAX_TWINS) return true;
		try {
			foreach ($same as $other) {
				$this->server['sha256'][$other] ??= hash('sha256', $imap->body($other));
				if (hash_equals($this->server['sha256'][$other], $sha256)) return true;
			}
		} catch (DEEC_Mail_ImapException $exception) {
			// Expunged meanwhile: not proven unique. Connection failures end the run as usual, so nothing is decided on them.
			if ($exception->category() !== 'protocol') throw $exception;
			return true;
		}
		return false;
	}

	// Marks local copies that are no longer on the server; nothing is deleted. Copies from an earlier UIDVALIDITY
	// are only marked ($complete) once every current server copy has been examined, so they can still be linked before.
	private function removed(int $clientId, int $mailboxId, int $validity, array $serverSet, bool $complete): int
	{
		$now = gmdate('Y-m-d H:i:s');
		$gone = [];
		if ($complete) $gone = array_map('intval', $this->db->fetchCol('SELECT id FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity <> ? AND serverremoved IS NULL', [$clientId, $mailboxId, self::FOLDER, $validity]));
		else foreach ($this->db->fetchAll('SELECT id, uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND serverremoved IS NULL', [$clientId, $mailboxId, self::FOLDER, $validity]) as $row) {
			if (!isset($serverSet[(int)$row['uid']])) $gone[] = (int)$row['id'];
		}
		foreach (array_chunk($gone, self::CHUNK) as $ids) {
			$this->db->query('UPDATE mailmessage SET serverremoved = ? WHERE clientid = ? AND mailboxid = ? AND id IN (' . implode(',', $ids) . ')', [$now, $clientId, $mailboxId]);
			$this->cancel($clientId, $ids);
		}
		return count($gone);
	}

	// A read state change waiting for (or refused at) a server location that no longer exists, or that now belongs to another
	// identity, is never written: the local read state stays, and where the message is on the server again its state applies.
	private function cancel(int $clientId, array $ids): void
	{
		if ($ids) $this->db->query('UPDATE mailmessageuser SET serverstate = NULL, serverattempts = 0 WHERE clientid = ? AND serverstate IS NOT NULL AND mailmessageid IN (' . implode(',', array_map('intval', $ids)) . ')', [$clientId]);
	}

	/**
	 * Read state changes the owner of a personal mailbox made in DEWAWI and that are still to be written, oldest first.
	 * Pending changes of anybody else (not the owner, or no longer a member) are cancelled instead.
	 */
	private function changes(array $mailbox): array
	{
		$clientId = (int)$mailbox['clientid'];
		$rows = $this->db->fetchAll('SELECT r.mailmessageid AS id, r.userid, r.seen, r.serverrevision AS revision, r.serverattempts AS attempts, m.folder, m.uidvalidity, m.uid, m.serverremoved,'
			. ' (r.userid = ? AND EXISTS (SELECT 1 FROM mailboxuser mu WHERE mu.clientid = r.clientid AND mu.mailboxid = m.mailboxid AND mu.userid = r.userid)) AS allowed'
			. ' FROM mailmessageuser r JOIN mailmessage m ON m.clientid = r.clientid AND m.id = r.mailmessageid'
			. ' WHERE r.clientid = ? AND r.serverstate = \'pending\' AND m.mailboxid = ? ORDER BY r.modified, r.mailmessageid LIMIT ' . self::FLAG_LIMIT,
			[(int)$mailbox['owneruserid'], $clientId, (int)$mailbox['id']]);
		$foreign = array_filter($rows, static fn($row) => !(int)$row['allowed']);
		$this->settle($clientId, $foreign, 'cancel');
		return array_values(array_diff_key($rows, $foreign));
	}

	/**
	 * Writes pending read state changes as \Seen and confirms each one only when the server reports the intended flag
	 * afterwards. A change is written only to the server location it was made for: same folder and UIDVALIDITY, still on
	 * the server; UIDs are never reused within a UIDVALIDITY, so no other message can be changed.
	 */
	private function write(DEEC_Mail_Imap $imap, array $mailbox, array $state, array $changes, float $deadline): array
	{
		$clientId = (int)$mailbox['clientid'];
		$counts = ['written' => 0, 'refused' => 0, 'cancelled' => 0];
		if (!$state['writable']) {
			// The server opens the INBOX read-only: the changes stay local until the owner changes the read state again.
			$this->settle($clientId, $changes, 'reject');
			return ['refused' => count($changes)] + $counts;
		}
		$valid = static fn($row) => $row['folder'] === self::FOLDER && (int)$row['uidvalidity'] === $state['uidvalidity'] && $row['serverremoved'] === null && (int)$row['uid'] > 0;
		$gone = array_filter($changes, static fn($row) => !$valid($row));
		$this->settle($clientId, $gone, 'cancel');
		$counts['cancelled'] = count($gone);
		// Attempts are counted before writing, so a server that drops the connection on every write ends up refusing the
		// change instead of blocking the retrieval of the mailbox.
		$spent = array_filter(array_diff_key($changes, $gone), static fn($row) => (int)$row['attempts'] >= self::FLAG_ATTEMPTS);
		$counts['refused'] = $this->settle($clientId, $spent, 'reject');
		foreach ([true, false] as $seen) {
			$rows = array_values(array_filter(array_diff_key($changes, $gone, $spent), static fn($row) => (bool)(int)$row['seen'] === $seen));
			foreach (array_chunk($rows, self::CHUNK) as $batch) {
				if (microtime(true) > $deadline - 15) break 2;
				$uids = array_map(static fn($row) => (int)$row['uid'], $batch);
				$this->settle($clientId, $batch, 'attempt');
				// A refusal is not final by itself: the flags read afterwards decide, also when another client set them.
				$imap->seen($uids, $seen);
				$flags = $imap->flags($uids);
				$done = array_filter($batch, static fn($row) => ($flags[(int)$row['uid']] ?? null) === $seen);
				$this->settle($clientId, $done, 'confirm');
				$counts['refused'] += $this->settle($clientId, array_diff_key($batch, $done), 'fail');
				$counts['written'] += count($done);
			}
		}
		return $counts;
	}

	/**
	 * Completes changes of exactly the revision that was written: a newer change of the same message stays pending.
	 * confirm: written; cancel: dropped; reject: refused; attempt: counted before writing; fail: not confirmed, refused once
	 * the attempts are used up. Returns the number now refused.
	 */
	private function settle(int $clientId, array $rows, string $outcome): int
	{
		$refused = 0;
		foreach (array_chunk(array_values($rows), self::CHUNK) as $batch) {
			$keys = '(mailmessageid, userid, serverrevision) IN (' . implode(',', array_map(static fn($row) => '(' . (int)$row['id'] . ',' . (int)$row['userid'] . ',' . (int)$row['revision'] . ')', $batch)) . ')';
			$set = ['confirm' => 'serverstate = NULL, serverattempts = 0', 'cancel' => 'serverstate = NULL, serverattempts = 0', 'reject' => 'serverstate = \'rejected\'',
				'attempt' => 'serverattempts = LEAST(serverattempts + 1, 255)', 'fail' => 'serverstate = IF(serverattempts >= ' . self::FLAG_ATTEMPTS . ', \'rejected\', serverstate)'][$outcome];
			$this->db->query('UPDATE mailmessageuser SET ' . $set . ' WHERE clientid = ? AND serverstate = \'pending\' AND ' . $keys, [$clientId]);
			if ($outcome === 'fail') $refused += (int)$this->db->fetchOne('SELECT COUNT(*) FROM mailmessageuser WHERE clientid = ? AND serverstate = \'rejected\' AND ' . $keys, [$clientId]);
		}
		return $outcome === 'reject' ? count($rows) : $refused;
	}

	/**
	 * Adopts the server's read state for the owner of a personal mailbox: every stored message of the current UIDVALIDITY
	 * that is still on the server and has no change of the owner waiting to be written (or refused) gets the server's \Seen.
	 * With CONDSTORE an unchanged HIGHESTMODSEQ proves that no flag changed since the last comparison; at least once per
	 * FULL_CHECK the flags are compared anyway. Returns the number of read states changed.
	 */
	private function adopt(DEEC_Mail_Imap $imap, array $mailbox, array $state): int
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$folder = $this->db->fetchRow('SELECT id, flagmodseq, flagsync FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND name = ?', [$clientId, $mailboxId, self::FOLDER]);
		if ($state['highestmodseq'] !== null && $folder['flagmodseq'] !== null && (int)$folder['flagmodseq'] === $state['highestmodseq'] && strtotime($folder['flagsync'] . ' UTC') >= time() - self::FULL_CHECK) return 0;
		$owner = (int)$mailbox['owneruserid'];
		$where = 'm.clientid = ? AND m.mailboxid = ? AND m.folder = ? AND m.uidvalidity = ? AND m.serverremoved IS NULL';
		$bind = [$clientId, $mailboxId, self::FOLDER, $state['uidvalidity']];
		$join = 'mailmessage m LEFT JOIN mailmessageuser r ON r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ' . $owner . ' WHERE ' . $where;
		$unseen = $imap->unseen();
		$local = array_map('intval', $this->db->fetchCol('SELECT m.uid FROM ' . $join . ' AND COALESCE(r.seen, m.seenatimport) = 0', $bind));
		$changed = 0;
		$now = gmdate('Y-m-d H:i:s');
		foreach ([1 => array_diff($local, $unseen), 0 => array_diff($unseen, $local)] as $seen => $uids) {
			foreach (array_chunk(array_values($uids), self::CHUNK) as $batch) {
				$in = ' AND m.uid IN (' . implode(',', $batch) . ')';
				$changed += (int)$this->db->fetchOne('SELECT COUNT(*) FROM ' . $join . $in . ' AND r.serverstate IS NULL', $bind);
				// Row by row atomic: a change the owner makes meanwhile is pending (or refused) and therefore kept.
				$this->db->query('INSERT INTO mailmessageuser (clientid, mailmessageid, userid, seen, modified) SELECT m.clientid, m.id, ?, ?, ? FROM mailmessage m WHERE ' . $where . $in
					. ' ON DUPLICATE KEY UPDATE modified = IF(serverstate IS NULL, VALUES(modified), modified), seen = IF(serverstate IS NULL, VALUES(seen), seen)', array_merge([$owner, $seen, $now], $bind));
			}
		}
		$this->db->update('mailfolder', ['flagmodseq' => $state['highestmodseq'], 'flagsync' => $now], ['clientid = ?' => $clientId, 'id = ?' => (int)$folder['id']]);
		return $changed;
	}

	/** Fills the search text of messages stored before it existed. */
	public function backfill(int $limit = 500): int
	{
		$rows = $this->db->fetchAll('SELECT id, clientid, bodytext, bodyhtml, recipients, cc FROM mailmessage WHERE searchtext IS NULL ORDER BY id LIMIT ' . max(1, $limit));
		foreach ($rows as $row) {
			$text = Mail_Service_Import::searchText($row['bodytext'], $row['bodyhtml'], $row['recipients'], $row['cc']);
			// An empty marker keeps messages without visible text from being selected again.
			$this->db->update('mailmessage', ['searchtext' => $text ?? ''], ['clientid = ?' => (int)$row['clientid'], 'id = ?' => (int)$row['id']]);
		}
		return count($rows);
	}
}
