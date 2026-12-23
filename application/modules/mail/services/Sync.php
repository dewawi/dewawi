<?php

// Synchronization of the folders of one IMAP mailbox into the local inbox: the INBOX in every run, further folders that
// are retrieved (Mail_Service_Folders::enabled()) on their own schedule, all over one connection. Messages are only read;
// in personal mailboxes the read state is also kept in step with the server (read state changes of the owner are written
// as \Seen to the folder they were made in, changes made elsewhere are adopted). Shared mailboxes keep an individual read
// state per member. The only other change is a move a user requested (Mail_Service_Move), executed here under the same
// lock when the request could not run at once.
// Identity: tenant + mailbox + server location (folder, UIDVALIDITY, UID). Each server copy maps to at most one
// local message and vice versa; content checksums alone never merge two messages that are both on the server.
// New arrivals: a message that arrives in the INBOX after a complete retrieval of it is a new arrival: in a shared mailbox
// an open request (shared processing, Mail_Model_Inbox::work()), in both kinds checked with AI where the mailbox does so
// automatically (Mail_Service_Ai::arrived()); initial imports, other folders and moved-in older messages are not.
class Mail_Service_Sync
{
	public const FOLDER = Mail_Service_Folders::INBOX;
	// The folder list is read again at most this often (and on requests and after a folder could not be opened).
	public const FOLDER_LIST = 900;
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
	// Tolerated difference between the clock of the mail server (arrival time) and of DEWAWI for new requests.
	private const ARRIVAL_SLACK = 3600;

	private Zend_Db_Adapter_Abstract $db;
	private array $limits;
	// Per run: messages and bytes still to fetch over all folders, and whether anything was fetched yet.
	private array $budget = [];
	// Per folder run: pending server UIDs, their metadata (loaded once when needed) and content hashes.
	private array $server = [];

	/** @param array{messages?: int, bytes?: int} $limits */
	public function __construct(Zend_Db_Adapter_Abstract $db, array $limits = [])
	{
		$this->db = $db;
		$this->limits = $limits + ['messages' => self::MAX_MESSAGES, 'bytes' => self::MAX_BYTES];
	}

	/**
	 * Mailboxes due for a run across the installation, in processing order: requested retrievals (of the mailbox or of one
	 * of its folders), then regular ones, then mailboxes still importing (the INBOX or further folders), each longest
	 * waiting first. Tenant scoping is applied per mailbox.
	 * @param list<int> $exclude @return list<array{id: int, clientid: int, importing: bool}>
	 */
	public function due(int $limit = 100, array $exclude = []): array
	{
		return array_map(static fn($row) => ['id' => (int)$row['id'], 'clientid' => (int)$row['clientid'], 'importing' => (bool)$row['importing']], $this->db->fetchAll(
			'SELECT b.id, b.clientid, (b.syncstatus <=> \'importing\' OR b.lastsuccess IS NULL OR b.folderpending > 0) AS importing,'
			. ' (b.syncrequested IS NOT NULL OR EXISTS (SELECT 1 FROM mailfolder f WHERE f.clientid = b.clientid AND f.mailboxid = b.id AND f.syncrequested IS NOT NULL AND f.serverremoved IS NULL)) AS requested FROM mailbox b'
			. ' WHERE b.deleted = 0 AND b.syncenabled = 1 AND b.syncblocked = 0 AND b.imaphost IS NOT NULL AND (b.syncrequested IS NOT NULL OR b.nextattempt IS NULL OR b.nextattempt <= ?)'
			. ($exclude ? ' AND b.id NOT IN (' . implode(',', array_map('intval', $exclude)) . ')' : '')
			. ' ORDER BY requested DESC, importing, b.nextattempt IS NOT NULL, b.nextattempt, b.id LIMIT ' . max(1, $limit), [gmdate('Y-m-d H:i:s')]));
	}

	// Named database lock held by a run and by account changes of the mailbox (Mail_Service_Mailbox::save()).
	public static function lock(int $clientId, int $mailboxId): string { return 'dewawi-mail-sync-' . $clientId . '-' . $mailboxId; }

	/** Runs one mailbox; returns identifiers, counters and a status code only. */
	public function run(int $clientId, int $mailboxId, float $deadline): array
	{
		$result = ['mailbox' => $mailboxId, 'client' => $clientId, 'status' => 'busy', 'imported' => 0, 'linked' => 0, 'skipped' => 0, 'removed' => 0, 'ambiguous' => 0, 'pending' => 0,
			'written' => 0, 'refused' => 0, 'cancelled' => 0, 'adopted' => 0, 'folders' => 0, 'failed' => 0, 'copied' => 0, 'copyfailed' => 0, 'moved' => 0, 'remaining' => 0, 'unclear' => 0];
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
					$this->budget = $this->limits + ['fetched' => false];
					$requested = $mailbox['syncrequested'] !== null;
					if ($requested || $mailbox['foldersync'] === null || strtotime($mailbox['foldersync'] . ' UTC') < time() - self::FOLDER_LIST) $this->discover($imap, $mailbox, $deadline);
					$folders = $this->folders($mailbox);
					// Copies of sent messages first (one APPEND each, Mail_Service_SentCopy), so this run can already import them.
					$copies = new Mail_Service_SentCopy($this->db);
					$result = $this->add($result, $copies->run($imap, $mailbox, $deadline));
					// Requested moves next: compared and executed before the folders are read, so this run finds the messages at their new location.
					$result = $this->add($result, (new Mail_Service_Move($this->db))->run($imap, $mailbox, $deadline));
					$changes = $mailbox['type'] === 'personal' ? $this->changes($mailbox, $folders) : [];
					// The INBOX first and in every run; a requested retrieval (also after account changes) compares it completely.
					$result = $this->process($imap, $mailbox, $folders[self::FOLDER], $changes[self::FOLDER] ?? [], $deadline, $requested, $attempt) + $result;
					$result = $this->add($result, $this->further($imap, $mailbox, $folders, $changes, $deadline, $attempt));
					$copies->match($clientId, $mailboxId);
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
		// Further folders still to retrieve now: their pending messages, at least one per due folder.
		$backlog = 0;
		if ($success) foreach ($this->folders($mailbox) as $folder) {
			if ($folder['name'] === self::FOLDER || !Mail_Service_Folders::enabled($mailbox['type'], $folder)) continue;
			if ($folder['syncrequested'] !== null || $folder['nextattempt'] === null || strtotime($folder['nextattempt'] . ' UTC') <= $now) $backlog += max(1, (int)$folder['pendingcount']);
		}
		// Continue an import (of the INBOX or of further folders) in the next slice; back off transient errors from 5 minutes up to 6 hours.
		$delay = $success ? ($status === 'importing' || $backlog ? 0 : self::INTERVAL) : min(self::MAX_BACKOFF, self::RETRY * 2 ** min(7, $failures - 1));
		$values = ['syncstatus' => $status, 'failures' => $failures, 'syncblocked' => $blocked ? 1 : 0, 'nextattempt' => gmdate('Y-m-d H:i:s', $now + $delay)];
		if ($success) $values += ['lastsuccess' => gmdate('Y-m-d H:i:s', $now), 'folderpending' => min(4294967295, $backlog)];
		$where = ['clientid = ?' => (int)$mailbox['clientid'], 'id = ?' => (int)$mailbox['id']];
		$this->db->update('mailbox', $values, $where);
		// A retrieval requested while this one was running is kept for the next run.
		$this->db->update('mailbox', ['syncrequested' => null], $where + ['syncrequested <= ?' => $attempt]);
	}

	/**
	 * Records the folder list of the server. Only a complete list (readable, with the INBOX, not cut) can show a folder as
	 * missing, and a missing folder counts as removed only when the server also refuses to open it; its messages are then
	 * marked as no longer on the server, nothing is deleted. A refused or unreadable list changes nothing.
	 */
	private function discover(DEEC_Mail_Imap $imap, array $mailbox, float $deadline): void
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$now = gmdate('Y-m-d H:i:s');
		$list = $imap->folders();
		if ($list !== null) {
			$listed = Mail_Service_Folders::parse($list, $imap->subscriptions());
			foreach (array_chunk($listed['folders'], 200) as $batch) {
				$bind = [];
				foreach ($batch as $folder) array_push($bind, $clientId, $mailboxId, $folder['name'], $folder['pathdelimiter'], $folder['role'], $folder['specialuse'], $folder['selectable'], $folder['subscribed'], $now);
				// A folder that is listed again is compared completely, so its messages are found at their location again.
				$this->db->query('INSERT INTO mailfolder (clientid, mailboxid, name, pathdelimiter, role, specialuse, selectable, subscribed, created) VALUES '
					. implode(',', array_fill(0, count($batch), '(?, ?, ?, ?, ?, ?, ?, ?, ?)'))
					. ' ON DUPLICATE KEY UPDATE pathdelimiter = VALUES(pathdelimiter), role = VALUES(role), specialuse = VALUES(specialuse), selectable = VALUES(selectable),'
					. ' subscribed = VALUES(subscribed), fullsync = IF(serverremoved IS NULL, fullsync, NULL), serverremoved = NULL', $bind);
			}
			if ($listed['complete']) {
				$known = $this->db->fetchCol('SELECT name FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND serverremoved IS NULL', [$clientId, $mailboxId]);
				foreach (array_diff($known, array_keys($listed['folders'])) as $name) {
					// Many missing folders (a renamed parent) are checked over several runs; the INBOX keeps its time.
					if (microtime(true) > $deadline - 30) break;
					if ($name === self::FOLDER) continue;
					try {
						$imap->examine($name);
						continue;
					} catch (DEEC_Mail_ImapException $exception) {
						if ($exception->category() !== 'folder') throw $exception;
					}
					$this->db->query('UPDATE mailfolder SET serverremoved = ?, syncrequested = NULL WHERE clientid = ? AND mailboxid = ? AND name = ?', [$now, $clientId, $mailboxId, $name]);
					$this->gone($clientId, $mailboxId, array_map('intval', $this->db->fetchCol('SELECT id FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND serverremoved IS NULL', [$clientId, $mailboxId, $name])));
				}
			}
		}
		// Also after a refused list: the next attempt follows with the regular interval.
		$this->db->update('mailbox', ['foldersync' => $now], ['clientid = ?' => $clientId, 'id = ?' => $mailboxId]);
	}

	/** Folders of the mailbox that are on the server, by name; the INBOX always exists. @return array<string, array> */
	private function folders(array $mailbox): array
	{
		$select = fn() => $this->db->fetchAll('SELECT * FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND serverremoved IS NULL ORDER BY id', [(int)$mailbox['clientid'], (int)$mailbox['id']]);
		$folders = array_column($select(), null, 'name');
		if (!isset($folders[self::FOLDER])) {
			$this->db->query('INSERT IGNORE INTO mailfolder (clientid, mailboxid, name, role, created) VALUES (?, ?, ?, ?, ?)', [(int)$mailbox['clientid'], (int)$mailbox['id'], self::FOLDER, 'inbox', gmdate('Y-m-d H:i:s')]);
			$folders = array_column($select(), null, 'name');
		}
		return $folders;
	}

	/**
	 * One folder: opened for writing only while the owner of a personal mailbox has changes to write in it, read state
	 * changes, new server copies, then the server's read state. Schedules the folder's next refresh.
	 */
	private function process(DEEC_Mail_Imap $imap, array $mailbox, array $folder, array $changes, float $deadline, bool $complete, string $attempt): array
	{
		$state = $changes ? $imap->select($folder['name']) : $imap->examine($folder['name']);
		$counts = $changes ? $this->write($imap, $mailbox, $folder, $state, $changes, $deadline) : [];
		$counts = $this->folder($imap, $mailbox, $folder, $state, $deadline, $complete, $attempt) + $counts;
		// While a folder is still importing, its new copies bring the server's read state along; the comparison of the
		// stored ones follows once the folder is complete, so an import does not compare the growing folder in every run.
		if ($mailbox['type'] === 'personal' && $counts['pending'] === 0 && microtime(true) < $deadline - 10) $counts['adopted'] = $this->adopt($imap, $mailbox, $folder, $state);
		if (microtime(true) < $deadline - 10) $this->deleted($imap, $mailbox, $folder, $state, (bool)$changes);
		$where = ['clientid = ?' => (int)$mailbox['clientid'], 'id = ?' => (int)$folder['id']];
		$importing = $counts['pending'] > 0;
		$this->db->update('mailfolder', ['syncstatus' => $importing ? 'importing' : 'ok', 'failures' => 0,
			'nextattempt' => gmdate('Y-m-d H:i:s', time() + ($importing ? 0 : Mail_Service_Folders::interval($folder)))], $where);
		$this->db->update('mailfolder', ['syncrequested' => null], $where + ['syncrequested <= ?' => $attempt]);
		return $counts;
	}

	/**
	 * Further folders after the INBOX, as long as time and the message budget of the run last: requested folders, folders
	 * with read state changes to write, then due folders (complete ones before importing ones, sent before archive and
	 * regular folders, longest waiting first). A folder the server refuses to open is retried later with growing waits;
	 * after any other failure in a folder the connection is not used any further, the INBOX result stays.
	 */
	private function further(DEEC_Mail_Imap $imap, array $mailbox, array $folders, array $changes, float $deadline, string $attempt): array
	{
		$now = time();
		$queue = [];
		foreach ($folders as $name => $folder) {
			if ($name === self::FOLDER || !Mail_Service_Folders::enabled($mailbox['type'], $folder)) continue;
			$urgency = $folder['syncrequested'] !== null ? 0 : (isset($changes[$name]) ? 1 : ($mailbox['syncrequested'] !== null || $folder['nextattempt'] === null || strtotime($folder['nextattempt'] . ' UTC') <= $now ? 2 : null));
			if ($urgency === null) continue;
			$queue[] = [$urgency, $folder['fullsync'] === null || (int)$folder['pendingcount'] > 0 ? 1 : 0, Mail_Service_Folders::priority($folder), (string)($folder['syncrequested'] ?? $folder['nextattempt']), (int)$folder['id'], $folder];
		}
		sort($queue);
		$counts = [];
		foreach ($queue as [$urgency, , , , , $folder]) {
			if (microtime(true) > $deadline - 20 || ($this->budget['messages'] < 1 && $urgency > 1)) break;
			try {
				$result = $this->process($imap, $mailbox, $folder, $changes[$folder['name']] ?? [], $deadline, $folder['syncrequested'] !== null, $attempt);
				unset($result['pending']);
				$counts = $this->add($counts, $result + ['folders' => 1]);
			} catch (DEEC_Mail_ImapException $exception) {
				$this->failed($mailbox, $folder, $exception->category());
				$counts = $this->add($counts, ['failed' => 1]);
				if ($exception->category() !== 'folder') break;
			}
		}
		return $counts;
	}

	private function failed(array $mailbox, array $folder, string $category): void
	{
		$failures = min(65535, (int)$folder['failures'] + 1);
		$this->db->update('mailfolder', ['syncstatus' => $category, 'failures' => $failures, 'syncrequested' => null,
			'nextattempt' => gmdate('Y-m-d H:i:s', time() + min(self::MAX_BACKOFF, self::RETRY * 2 ** min(7, $failures - 1)))], ['clientid = ?' => (int)$mailbox['clientid'], 'id = ?' => (int)$folder['id']]);
		// A folder that cannot be opened may have been renamed or removed: the next run reads the folder list again.
		if ($category === 'folder') $this->db->update('mailbox', ['foldersync' => null], ['clientid = ?' => (int)$mailbox['clientid'], 'id = ?' => (int)$mailbox['id']]);
	}

	/** Sums the counters of $counts into $result. */
	private function add(array $result, array $counts): array
	{
		foreach ($counts as $key => $value) $result[$key] = ($result[$key] ?? 0) + $value;
		return $result;
	}

	/**
	 * Retrieves new server copies of one folder. Between complete comparisons only the UIDs from the recorded `uidnext` on
	 * are searched; every doubt (other UIDVALIDITY, missing UIDNEXT, unfinished import, a server copy below `uidnext` that
	 * left, a requested retrieval or the periodic check) falls back to the complete comparison of all server UIDs.
	 */
	private function folder(DEEC_Mail_Imap $imap, array $mailbox, array $folder, array $state, float $deadline, bool $complete, string $attempt): array
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$name = $folder['name'];
		$validity = $state['uidvalidity'];
		// A copy of the INBOX is a new arrival only when it was added after the last complete retrieval of this UIDVALIDITY
		// (UID from `arrivaluid` on) and also arrived on the server since then: an initial import, a new UIDVALIDITY or an
		// older message moved into the INBOX by another client is none.
		$arrival = $name === self::FOLDER && $folder['arrivaluid'] !== null && (int)$folder['uidvalidity'] === $validity
			? [(int)$folder['arrivaluid'], strtotime($folder['arrivalsince'] . ' UTC') - self::ARRIVAL_SLACK] : null;
		$counts = ['imported' => 0, 'linked' => 0, 'skipped' => 0, 'removed' => 0, 'ambiguous' => 0];
		$arrivals = $complete ? null : $this->arrivals($imap, $folder, $state);
		if ($arrivals !== null) {
			// Only server copies from `uidnext` on can be new; every one below it is stored or skipped and still on the server.
			$from = (int)$folder['uidnext'];
			$server = $arrivals;
			if ($server) {
				$known = array_flip(array_map('intval', $this->db->fetchCol('SELECT uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND uid >= ? AND serverremoved IS NULL', [$clientId, $mailboxId, $name, $validity, $from])));
				$skipped = array_map('intval', $this->db->fetchCol('SELECT uid FROM mailskip WHERE clientid = ? AND mailfolderid = ? AND uidvalidity = ? AND uid >= ?', [$clientId, (int)$folder['id'], $validity, $from]));
			} else {
				[$known, $skipped] = [[], []];
			}
		} else {
			$server = $imap->search();
			$serverSet = array_flip($server);
			// Copies that left this UIDVALIDITY first, so a message moved back to the folder is linked instead of duplicated.
			$counts['removed'] = $this->removed($clientId, $mailboxId, $name, $validity, $serverSet, false);
			// A location marked removed (when the folder was missing from the server) that is listed again is the same message:
			// UIDs are never reused within a UIDVALIDITY of a folder name.
			$back = [];
			foreach ($this->db->fetchAll('SELECT id, uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND serverremoved IS NOT NULL', [$clientId, $mailboxId, $name, $validity]) as $row) {
				if (isset($serverSet[(int)$row['uid']])) $back[] = (int)$row['id'];
			}
			foreach (array_chunk($back, self::CHUNK) as $ids) $this->db->query('UPDATE mailmessage SET serverremoved = NULL WHERE clientid = ? AND mailboxid = ? AND id IN (' . implode(',', $ids) . ')', [$clientId, $mailboxId]);
			// Locally known locations of the current UIDVALIDITY: stored messages and skipped server copies.
			$known = array_flip(array_map('intval', $this->db->fetchCol('SELECT uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND serverremoved IS NULL', [$clientId, $mailboxId, $name, $validity])));
			$skipped = array_map('intval', $this->db->fetchCol('SELECT uid FROM mailskip WHERE clientid = ? AND mailfolderid = ? AND uidvalidity = ?', [$clientId, (int)$folder['id'], $validity]));
		}
		$pending = array_values(array_filter(array_reverse($server), static fn($uid) => !isset($known[$uid])));
		$pending = array_values(array_diff($pending, $skipped));
		$this->server = ['imap' => $imap, 'pending' => $pending, 'meta' => null, 'sha256' => []];

		// Newest first, within the message, byte and time budgets of the run; the rest continues at the next run.
		$budget = &$this->budget;
		$processed = [];
		foreach (array_chunk(array_slice($pending, 0, max(0, $budget['messages'])), 100) as $batch) {
			$metadata = $imap->metadata($batch);
			foreach ($batch as $uid) {
				// Expunged in the meantime: no longer pending.
				if (!isset($metadata[$uid])) continue;
				$meta = $metadata[$uid];
				if ($budget['messages'] < 1 || microtime(true) > $deadline - 15) break 2;
				if ($meta['size'] > DEEC_Mail_Parser::MAX_SIZE) { $this->skip($folder, $validity, $uid, 'too_large', $meta['size']); $counts['skipped']++; $processed[] = $uid; continue; }
				if ($meta['size'] > $budget['bytes'] && $budget['fetched']) break 2;
				$raw = $imap->body($uid);
				$budget['messages']--;
				$budget['bytes'] -= strlen($raw);
				$budget['fetched'] = true;
				$processed[] = $uid;
				$arrived = $arrival !== null && $uid >= $arrival[0] && $meta['internaldate'] !== null && $meta['internaldate']->getTimestamp() >= $arrival[1];
				$outcome = $this->store($mailbox, $folder, $validity, $uid, $raw, $meta, $arrived);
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
			if ($remaining === 0) $counts['removed'] += $this->removed($clientId, $mailboxId, $name, $validity, $serverSet, true);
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
		// The boundary of new requests moves with each complete retrieval; while copies are pending it stays, so they still
		// count. It belongs to one UIDVALIDITY.
		if ($remaining === 0) $values += ['arrivaluid' => $values['uidnext'], 'arrivalsince' => $attempt];
		elseif ((int)$folder['uidvalidity'] !== $validity) $values += ['arrivaluid' => null, 'arrivalsince' => null];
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
	private function store(array $mailbox, array $folder, int $validity, int $uid, string $raw, array $meta, bool $arrived = false): string
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$name = $folder['name'];
		$source = ['type' => 'imap', 'folder' => $name, 'uidvalidity' => $validity, 'uid' => $uid, 'internaldate' => $meta['internaldate'], 'seen' => $meta['seen'], 'arrival' => $arrived];
		$key = Mail_Service_Import::sourceKey('', $source);
		$sha256 = hash('sha256', $raw);
		// Link a local message without a current server location (an imported .eml file, a copy from an earlier UIDVALIDITY
		// of this folder, or a copy that left another folder: a move) only when the match is unique on both sides: exactly
		// one such candidate has the same content, size and, for IMAP copies, arrival time, and no other server copy of
		// this folder could be the same message. Messages that are still on the server at their location never qualify.
		$candidates = $this->db->fetchAll('SELECT id, source, receivedutc FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND rawsha256 = ? AND rawsize = ?'
			. ' AND (folder IS NULL OR serverremoved IS NOT NULL OR (folder = ? AND uidvalidity <> ?))'
			. ' AND NOT EXISTS (SELECT 1 FROM mailmessagesource s WHERE s.clientid = mailmessage.clientid AND s.mailboxid = mailmessage.mailboxid AND s.sourcekey = ?)',
			[$clientId, $mailboxId, $sha256, strlen($raw), $name, $validity, $key]);
		$date = $meta['internaldate'] ? $meta['internaldate']->format('Y-m-d H:i:s') : null;
		$candidates = array_values(array_filter($candidates, static fn($row) => $row['source'] !== 'imap' || $date === null || $row['receivedutc'] === $date));
		$ambiguous = count($candidates) > 1 || ($candidates && $this->twin($mailbox, $name, $validity, $uid, $sha256, strlen($raw), $candidates[0]['source'] === 'imap' ? $date : null));
		if (count($candidates) === 1 && !$ambiguous) {
			$id = (int)$candidates[0]['id'];
			$this->db->beginTransaction();
			try {
				$this->db->insert('mailmessagesource', ['clientid' => $clientId, 'mailboxid' => $mailboxId, 'sourcekey' => $key, 'mailmessageid' => $id, 'created' => gmdate('Y-m-d H:i:s')]);
				$this->db->update('mailmessage', ['folder' => $name, 'uidvalidity' => $validity, 'uid' => $uid, 'serverremoved' => null, 'serverdeleted' => null], ['clientid = ?' => $clientId, 'id = ?' => $id]);
				// A change made for the earlier location (also in another folder) is never written to the new one.
				$this->cancel($clientId, [$id]);
				$this->db->commit();
			} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
			return 'linked';
		}
		try {
			// A copy whose identity is in doubt is never a new arrival, nor one whose content is already stored in this mailbox:
			// copied or moved in from another folder (the INBOX is retrieved before the folder it left).
			$arrived = $arrived && !$ambiguous && !$this->db->fetchOne('SELECT 1 FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND rawsha256 = ? AND rawsize = ? LIMIT 1', [$clientId, $mailboxId, $sha256, strlen($raw)]);
			$result = (new Mail_Service_Import($this->db, 0))->import($clientId, $mailboxId, $raw, ['arrival' => $arrived] + $source);
		} catch (InvalidArgumentException $exception) {
			$reason = preg_match('/^MAIL_[A-Z_]{1,27}$/D', $exception->getMessage()) ? strtolower(substr($exception->getMessage(), 5)) : 'unreadable';
			$this->skip($folder, $validity, $uid, $reason, strlen($raw));
			return 'skipped';
		}
		return $ambiguous && $result['created'] ? 'ambiguous' : 'imported';
	}

	// Another server copy of the current UIDVALIDITY with the same content (and arrival time, if given): already stored,
	// or still pending in this or a later run. Pending copies of the same size are compared by content.
	private function twin(array $mailbox, string $name, int $validity, int $uid, string $sha256, int $size, ?string $date): bool
	{
		$sql = 'SELECT 1 FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND uid <> ? AND serverremoved IS NULL AND rawsha256 = ? AND rawsize = ?';
		$bind = [(int)$mailbox['clientid'], (int)$mailbox['id'], $name, $validity, $uid, $sha256, $size];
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
	private function removed(int $clientId, int $mailboxId, string $name, int $validity, array $serverSet, bool $complete): int
	{
		$gone = [];
		if ($complete) $gone = array_map('intval', $this->db->fetchCol('SELECT id FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity <> ? AND serverremoved IS NULL', [$clientId, $mailboxId, $name, $validity]));
		else foreach ($this->db->fetchAll('SELECT id, uid FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND serverremoved IS NULL', [$clientId, $mailboxId, $name, $validity]) as $row) {
			if (!isset($serverSet[(int)$row['uid']])) $gone[] = (int)$row['id'];
		}
		return $this->gone($clientId, $mailboxId, $gone);
	}

	private function gone(int $clientId, int $mailboxId, array $ids): int
	{
		$now = gmdate('Y-m-d H:i:s');
		foreach (array_chunk($ids, self::CHUNK) as $batch) {
			$this->db->query('UPDATE mailmessage SET serverremoved = ? WHERE clientid = ? AND mailboxid = ? AND id IN (' . implode(',', $batch) . ')', [$now, $clientId, $mailboxId]);
			$this->cancel($clientId, $batch);
		}
		return count($ids);
	}

	// A read state change waiting for (or refused at) a server location that no longer exists, or that now belongs to another
	// identity, is never written: the local read state stays, and where the message is on the server again its state applies.
	private function cancel(int $clientId, array $ids): void
	{
		if ($ids) $this->db->query('UPDATE mailmessageuser SET serverstate = NULL, serverattempts = 0 WHERE clientid = ? AND serverstate IS NOT NULL AND mailmessageid IN (' . implode(',', array_map('intval', $ids)) . ')', [$clientId]);
	}

	/**
	 * Read state changes the owner of a personal mailbox made in DEWAWI and that are still to be written, oldest first,
	 * by folder name. Pending changes of anybody else (not the owner, or no longer a member) and changes in folders that
	 * are not retrieved (any more) are cancelled instead.
	 * @return array<string, list<array>>
	 */
	private function changes(array $mailbox, array $folders): array
	{
		$clientId = (int)$mailbox['clientid'];
		$rows = $this->db->fetchAll('SELECT r.mailmessageid AS id, r.userid, r.seen, r.serverrevision AS revision, r.serverattempts AS attempts, m.folder, m.uidvalidity, m.uid, m.serverremoved,'
			. ' (r.userid = ? AND EXISTS (SELECT 1 FROM mailboxuser mu WHERE mu.clientid = r.clientid AND mu.mailboxid = m.mailboxid AND mu.userid = r.userid)) AS allowed'
			. ' FROM mailmessageuser r JOIN mailmessage m ON m.clientid = r.clientid AND m.id = r.mailmessageid'
			. ' WHERE r.clientid = ? AND r.serverstate = \'pending\' AND m.mailboxid = ? ORDER BY r.modified, r.mailmessageid LIMIT ' . self::FLAG_LIMIT,
			[(int)$mailbox['owneruserid'], $clientId, (int)$mailbox['id']]);
		$foreign = array_filter($rows, static fn($row) => !(int)$row['allowed'] || !isset($folders[$row['folder']]) || !Mail_Service_Folders::enabled($mailbox['type'], $folders[$row['folder']]));
		$this->settle($clientId, $foreign, 'cancel');
		$changes = [];
		foreach (array_diff_key($rows, $foreign) as $row) $changes[$row['folder']][] = $row;
		return $changes;
	}

	/**
	 * Writes pending read state changes of the selected folder as \Seen and confirms each one only when the server reports
	 * the intended flag afterwards. A change is written only to the server location it was made for: same folder and
	 * UIDVALIDITY, still on the server; UIDs are never reused within a UIDVALIDITY, so no other message can be changed.
	 */
	private function write(DEEC_Mail_Imap $imap, array $mailbox, array $folder, array $state, array $changes, float $deadline): array
	{
		$clientId = (int)$mailbox['clientid'];
		$counts = ['written' => 0, 'refused' => 0, 'cancelled' => 0];
		if (!$state['writable']) {
			// The server opens the folder read-only: the changes stay local until the owner changes the read state again.
			$this->settle($clientId, $changes, 'reject');
			return ['refused' => count($changes)] + $counts;
		}
		$valid = static fn($row) => $row['folder'] === $folder['name'] && (int)$row['uidvalidity'] === $state['uidvalidity'] && $row['serverremoved'] === null && (int)$row['uid'] > 0;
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
	 * Adopts the server's read state of one folder for the owner of a personal mailbox: every stored message of the current
	 * UIDVALIDITY that is still on the server and has no change of the owner waiting to be written (or refused) gets the
	 * server's \Seen.
	 * With CONDSTORE an unchanged HIGHESTMODSEQ proves that no flag changed since the last comparison; at least once per
	 * FULL_CHECK the flags are compared anyway. Returns the number of read states changed.
	 */
	private function adopt(DEEC_Mail_Imap $imap, array $mailbox, array $folder, array $state): int
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$folder = $this->db->fetchRow('SELECT id, name, flagmodseq, flagsync FROM mailfolder WHERE clientid = ? AND id = ?', [$clientId, (int)$folder['id']]);
		if ($state['highestmodseq'] !== null && $folder['flagmodseq'] !== null && (int)$folder['flagmodseq'] === $state['highestmodseq'] && strtotime($folder['flagsync'] . ' UTC') >= time() - self::FULL_CHECK) return 0;
		$owner = (int)$mailbox['owneruserid'];
		$where = 'm.clientid = ? AND m.mailboxid = ? AND m.folder = ? AND m.uidvalidity = ? AND m.serverremoved IS NULL';
		$bind = [$clientId, $mailboxId, $folder['name'], $state['uidvalidity']];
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

	/**
	 * Records which stored messages of one folder another client marked \Deleted without expunging them (serverdeleted),
	 * from one complete read-only search in the folder opened with EXAMINE (again after a SELECT for read state changes):
	 * marks the listed UIDs, clears the mark of stored UIDs below UIDNEXT that are no longer listed (also undeleted
	 * elsewhere) and records the time of the check (deletedsync), all in one transaction; a refused search or any failure
	 * writes nothing and keeps the earlier time. A changed UIDVALIDITY only makes the state unknown (deletedsync NULL)
	 * until the next run; without UIDNEXT nothing is cleared and the time stays. Only the location of this tenant,
	 * mailbox, folder and UIDVALIDITY is touched, never the server.
	 */
	private function deleted(DEEC_Mail_Imap $imap, array $mailbox, array $folder, array $state, bool $selected): void
	{
		$clientId = (int)$mailbox['clientid'];
		$mailboxId = (int)$mailbox['id'];
		$where = ['clientid = ?' => $clientId, 'mailboxid = ?' => $mailboxId, 'id = ?' => (int)$folder['id']];
		$validity = $state['uidvalidity'];
		if ($selected) $state = $imap->examine($folder['name']);
		if ($state['uidvalidity'] !== $validity || ($folder['uidvalidity'] !== null && (int)$folder['uidvalidity'] !== $validity)) {
			$this->db->update('mailfolder', ['deletedsync' => null], $where);
			return;
		}
		$checked = gmdate('Y-m-d H:i:s');
		$server = $imap->deleted();
		if ($server === null) return;
		$listed = array_flip($server);
		$location = 'clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND serverremoved IS NULL';
		$bind = [$clientId, $mailboxId, $folder['name'], $validity];
		$this->db->beginTransaction();
		try {
			foreach (array_chunk($server, self::CHUNK) as $batch) {
				$this->db->query('UPDATE mailmessage SET serverdeleted = ? WHERE ' . $location . ' AND serverdeleted IS NULL AND uid IN (' . implode(',', $batch) . ')', array_merge([$checked], $bind));
			}
			if ($state['uidnext'] !== null) {
				$cleared = [];
				foreach ($this->db->fetchAll('SELECT id, uid FROM mailmessage WHERE ' . $location . ' AND serverdeleted IS NOT NULL AND uid < ?', array_merge($bind, [$state['uidnext']])) as $row) {
					if (!isset($listed[(int)$row['uid']])) $cleared[] = (int)$row['id'];
				}
				foreach (array_chunk($cleared, self::CHUNK) as $batch) {
					$this->db->query('UPDATE mailmessage SET serverdeleted = NULL WHERE clientid = ? AND mailboxid = ? AND id IN (' . implode(',', $batch) . ')', [$clientId, $mailboxId]);
				}
			}
			$this->checking();
			if ($state['uidnext'] !== null) $this->db->update('mailfolder', ['deletedsync' => $checked], $where);
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			throw $exception;
		}
	}

	// Called inside the transaction of deleted() before it commits; tests override it to prove that a failure writes nothing.
	protected function checking(): void {}

	// Messages still without search text (NULL), found through the index search_pending (migration 012): a complete index
	// costs one index lookup per start, not a scan of the message table. No order is needed, every message is reached.
	public const BACKFILL = 'SELECT id, clientid, bodytext, bodyhtml, recipients, cc FROM mailmessage WHERE searchtext IS NULL';

	// Messages without recorded mass mail features (NULL), found through the index bulk_pending (migration 021).
	public const BULK_BACKFILL = 'SELECT id, clientid, mailboxid, rawpath, rawsha256 FROM mailmessage WHERE bulkkind IS NULL';

	/** Fills the search text of messages stored before it existed, at most $limit per worker start. */
	public function backfill(int $limit = 500): int
	{
		$rows = $this->db->fetchAll(self::BACKFILL . ' LIMIT ' . max(1, $limit));
		foreach ($rows as $row) {
			$text = Mail_Service_Import::searchText($row['bodytext'], $row['bodyhtml'], $row['recipients'], $row['cc']);
			// An empty marker keeps messages without visible text from being selected again.
			$this->db->update('mailmessage', ['searchtext' => $text ?? ''], ['clientid = ?' => (int)$row['clientid'], 'id = ?' => (int)$row['id']]);
		}
		return count($rows);
	}

	/**
	 * Records the mass mail features of messages stored before they existed, at most $limit per worker start, from the
	 * head of the stored original. Without a readable original the empty marker records none.
	 */
	public function bulkBackfill(int $limit = 500): int
	{
		$rows = $this->db->fetchAll(self::BULK_BACKFILL . ' LIMIT ' . max(1, $limit));
		foreach ($rows as $row) {
			$found = DEEC_Mail_Parser::bulk(self::head($row));
			$this->db->update('mailmessage', ['bulkkind' => $found['kind'], 'bulkkey' => $found['key']], ['clientid = ?' => (int)$row['clientid'], 'id = ?' => (int)$row['id']]);
		}
		return count($rows);
	}

	/**
	 * Counts the files of messages stored before their file count existed (Mail_Service_Import::fileCount()), from their
	 * stored parts and HTML text only, never from the mail server: the next $limit message IDs after the cursor of the
	 * worker per start, so a start reads a short range of the primary key and, once all are counted, only the few new IDs
	 * (new messages are counted at import). Each message is written only while its count is still empty, so a repeated
	 * range changes nothing. Returns the number of messages counted.
	 */
	public function fileBackfill(int $limit = 500): int
	{
		$from = (int)$this->db->fetchOne('SELECT filecursor FROM mailworker WHERE id = 1');
		$to = (int)$this->db->fetchOne('SELECT MAX(id) FROM (SELECT id FROM mailmessage WHERE id > ? ORDER BY id LIMIT ' . max(1, $limit) . ') ids', [$from]);
		if ($to === 0) return 0;
		$range = 'id > ' . $from . ' AND id <= ' . $to . ' AND filecount IS NULL';
		$counted = $this->db->query('UPDATE mailmessage SET filecount = 0 WHERE ' . $range . ' AND attachmentcount = 0')->rowCount();
		// One message at a time: an HTML text can be large.
		foreach ($this->db->fetchAll('SELECT id, clientid, attachmentcount FROM mailmessage WHERE ' . $range) as $row) {
			$key = ['clientid = ?' => (int)$row['clientid'], 'id = ?' => (int)$row['id']];
			$html = $this->db->fetchOne('SELECT bodyhtml FROM mailmessage WHERE clientid = ? AND id = ?', array_values($key));
			$parts = $this->db->fetchAll('SELECT contenttype, contentid FROM mailattachment WHERE clientid = ? AND mailmessageid = ?', array_values($key));
			$counted += $this->db->update('mailmessage', ['filecount' => Mail_Service_Import::fileCount((int)$row['attachmentcount'], $parts, $html === false ? null : $html)], $key + ['filecount IS NULL']);
		}
		$this->db->update('mailworker', ['filecursor' => $to], ['id = ?' => 1]);
		return $counted;
	}

	// The header part of a stored original at its expected private path, '' if it cannot be read.
	private static function head(array $message): string
	{
		try {
			$expected = Mail_Model_Database::rawPath((int)$message['clientid'], (int)$message['mailboxid'], (string)$message['rawsha256']);
			if (!hash_equals($expected, (string)$message['rawpath'])) return '';
			$path = realpath(BASE_PATH) . '/' . $expected;
			DEEC_Emailattachment::checkPath($path);
		} catch (InvalidArgumentException $exception) {
			return '';
		}
		$handle = is_file($path) && !is_link($path) ? @fopen($path, 'rb') : false;
		if (!$handle) return '';
		$head = (string)fread($handle, DEEC_Mail_Parser::MAX_HEADER_SIZE);
		fclose($handle);
		return $head;
	}
}
