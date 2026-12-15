<?php

/**
 * Copies of sent messages in the Sent folder on the mail server, written by the mail worker for mailboxes whose owner
 * or administrator switched it on (mailbox.sentcopy). Only after the SMTP server accepted the message, only the exact
 * prepared message (same bytes and Message-ID), only to the folder the server marks as \Sent (RFC 6154) or one chosen
 * explicitly, never to the INBOX. The only write is one APPEND per message (RFC 9051 6.3.12).
 *
 * copystate: wait (send not finished), pending, append (APPEND started: stored or not is unknown until reconciled),
 * done (location known by UIDVALIDITY and UID), failed (refused or not found three times), unclear (the folder's
 * UIDVALIDITY changed before the copy was found: needs a person), missing (no Sent folder). The location comes from
 * APPENDUID (RFC 4315) or from comparing the complete content of messages that arrived after the APPEND began; the
 * Message-ID alone never identifies the copy.
 */
class Mail_Service_SentCopy
{
	public const ATTEMPTS = 3;
	public const PER_RUN = 20;

	private Zend_Db_Adapter_Abstract $db;

	public function __construct(Zend_Db_Adapter_Abstract $db) { $this->db = $db; }

	/** Target folder name of a mailbox: the explicitly chosen one, otherwise the verified \Sent folder; null when none. */
	public static function folder(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId, ?int $folderId): ?string
	{
		$row = $folderId !== null
			? $db->fetchRow('SELECT name FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND id = ? AND selectable = 1 AND serverremoved IS NULL AND name <> ?', [$clientId, $mailboxId, $folderId, Mail_Service_Folders::INBOX])
			: $db->fetchRow("SELECT name FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND role = 'sent' AND specialuse = 1 AND selectable = 1 AND serverremoved IS NULL AND name <> ? ORDER BY id LIMIT 1",
				[$clientId, $mailboxId, Mail_Service_Folders::INBOX]);
		return $row ? (string)$row['name'] : null;
	}

	/** Copies due for a mailbox (counted for the worker's due check). */
	public static function due(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId): bool
	{
		return (bool)$db->fetchOne("SELECT 1 FROM mailsend WHERE copystate IN ('pending', 'append') AND clientid = ? AND copymailboxid = ? LIMIT 1", [$clientId, $mailboxId]);
	}

	/** Writes and reconciles the due copies of a mailbox over its open connection; returns counters only. */
	public function run(DEEC_Mail_Imap $imap, array $mailbox, float $deadline): array
	{
		$counts = ['copied' => 0, 'copyfailed' => 0];
		$clientId = (int)$mailbox['clientid'];
		$rows = $this->db->fetchAll("SELECT id, copystate, copyfolder, copyuidvalidity, copyuidnext, copyattempts, rawpath, rawsize, rawsha256 FROM mailsend WHERE copystate IN ('pending', 'append') AND clientid = ? AND copymailboxid = ?"
			. " AND state IN ('accepted', 'partial') ORDER BY id LIMIT " . self::PER_RUN, [$clientId, (int)$mailbox['id']]);
		foreach ($rows as $row) {
			if (microtime(true) > $deadline - 5) break;
			$where = ['clientid = ?' => $clientId, 'id = ?' => (int)$row['id'], 'copystate = ?' => $row['copystate']];
			if ($row['copyfolder'] === null) { $this->db->update('mailsend', ['copystate' => 'missing', 'copychanged' => gmdate('Y-m-d H:i:s')], $where); continue; }
			try {
				$raw = Mail_Model_Database::read((string)$row['rawpath'], (int)$row['rawsize'], (string)$row['rawsha256']);
				$state = $imap->examine((string)$row['copyfolder']);
				if ($row['copystate'] === 'append') {
					$outcome = $this->reconcile($imap, $row, $state, $raw);
				} else {
					// Recorded before the APPEND, so an interrupted one can be found again among the newer messages.
					$this->db->update('mailsend', ['copystate' => 'append', 'copyuidvalidity' => $state['uidvalidity'], 'copyuidnext' => $state['uidnext'], 'copyattempts' => (int)$row['copyattempts'] + 1,
						'copychanged' => gmdate('Y-m-d H:i:s')], $where);
					$where['copystate = ?'] = 'append';
					$row = ['copystate' => 'append', 'copyuidvalidity' => $state['uidvalidity'], 'copyuidnext' => $state['uidnext'], 'copyattempts' => (int)$row['copyattempts'] + 1] + $row;
					$result = $imap->append((string)$row['copyfolder'], $raw);
					if ($result === null) $outcome = ['copystate' => (int)$row['copyattempts'] >= self::ATTEMPTS ? 'failed' : 'pending'];
					elseif ($result && $result[0] === (int)$state['uidvalidity']) $outcome = ['copystate' => 'done', 'copyuid' => $result[1]];
					else $outcome = $this->reconcile($imap, $row, $imap->examine((string)$row['copyfolder']), $raw);
				}
			} catch (DEEC_Mail_ImapException $exception) {
				// An interrupted APPEND stays 'append' and is reconciled with the next run; the connection is gone.
				if ($exception->category() !== 'folder') throw $exception;
				$outcome = ['copystate' => 'failed'];
			} catch (RuntimeException $exception) {
				$outcome = ['copystate' => 'failed'];
			}
			$this->db->update('mailsend', $outcome + ['copychanged' => gmdate('Y-m-d H:i:s')], $where);
			$counts[$outcome['copystate'] === 'done' ? 'copied' : 'copyfailed'] += in_array($outcome['copystate'], ['done', 'failed', 'unclear'], true) ? 1 : 0;
		}
		return $counts;
	}

	/** Finds an APPENDed copy by its complete content among the messages that arrived since; never by Message-ID. */
	private function reconcile(DEEC_Mail_Imap $imap, array $row, array $state, string $raw): array
	{
		if ($row['copyuidvalidity'] === null || (int)$state['uidvalidity'] !== (int)$row['copyuidvalidity']) return ['copystate' => 'unclear'];
		$from = max(1, (int)$row['copyuidnext']);
		$candidates = array_filter($imap->search($from), fn(int $uid) => $uid >= $from);
		$sizes = $candidates ? $imap->metadata(array_slice(array_values($candidates), 0, 200)) : [];
		foreach ($sizes as $uid => $meta) {
			if ((int)($meta['size'] ?? -1) !== strlen($raw)) continue;
			if (hash_equals((string)$row['rawsha256'], hash('sha256', $imap->body((int)$uid)))) return ['copystate' => 'done', 'copyuid' => (int)$uid];
		}
		return ['copystate' => (int)$row['copyattempts'] >= self::ATTEMPTS ? 'failed' : 'pending'];
	}

	/**
	 * Links stored copies (imported from the Sent folder) to their attempts by mailbox, folder, UIDVALIDITY and UID, and
	 * gives the copy the ERP assignments of the sent message, so it appears once in the history.
	 */
	public function match(int $clientId, int $mailboxId): int
	{
		$rows = $this->db->fetchAll("SELECT s.id, m.id AS messageid, s.userid FROM mailsend s JOIN mailmessage m ON m.clientid = s.clientid AND m.mailboxid = s.copymailboxid AND m.folder = s.copyfolder"
			. " AND m.uidvalidity = s.copyuidvalidity AND m.uid = s.copyuid WHERE s.clientid = ? AND s.copymailboxid = ? AND s.copystate = 'done' AND s.mailmessageid IS NULL LIMIT 200", [$clientId, $mailboxId]);
		foreach ($rows as $row) {
			$this->db->beginTransaction();
			try {
				$now = gmdate('Y-m-d H:i:s');
				$this->db->update('mailsend', ['mailmessageid' => (int)$row['messageid']], ['clientid = ?' => $clientId, 'id = ?' => (int)$row['id'], 'mailmessageid IS NULL']);
				foreach ($this->db->fetchAll('SELECT targettype, targetclientid, targetid FROM mailsendlink WHERE clientid = ? AND mailsendid = ?', [$clientId, (int)$row['id']]) as $link) {
					$values = ['clientid' => $clientId, 'mailmessageid' => (int)$row['messageid']] + $link;
					if (!$this->db->query('INSERT IGNORE INTO mailmessagelink (clientid, mailmessageid, targettype, targetclientid, targetid, created, createdby) VALUES (?, ?, ?, ?, ?, ?, ?)',
						[...array_values($values), $now, (int)$row['userid']])->rowCount()) continue;
					$this->db->insert('mailmessagelinklog', $values + ['action' => 'sent', 'actor' => (int)$row['userid'], 'created' => $now]);
				}
				$this->db->commit();
			} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		}
		return count($rows);
	}
}
