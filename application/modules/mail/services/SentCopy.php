<?php

/**
 * Copies of sent messages in the Sent folder on the mail server, written by the mail worker for mailboxes whose owner
 * or administrator switched it on (mailbox.sentcopy). Only after the SMTP server accepted the message, only the exact
 * prepared message (same bytes and Message-ID), only to the folder the server marks as \Sent (RFC 6154; exactly one) or
 * one chosen explicitly, never to the INBOX. The only write is one APPEND per message (RFC 9051 6.3.12).
 *
 * Before writing, the basis of the copy is checked again: the option, the account it was planned for when sending
 * (copybinding), the target folder and the author's right to the mailbox. Then the folder is searched for the message:
 * a copy the provider stored itself, or one of an earlier APPEND, is taken instead of writing another one.
 *
 * copystate: wait (send not finished), pending, append (APPEND started: the folder is searched completely before
 * anything else happens), done (location known by UIDVALIDITY and UID), failed (refused three times; the author may
 * allow it again), unclear (UIDVALIDITY changed, several or unproven messages with this Message-ID, or the basis
 * changed after an APPEND: needs a person, never written again), missing (no unique Sent folder), skipped (option,
 * account, folder or right changed before writing: not written). The location comes from APPENDUID (RFC 4315) with the
 * folder's UIDVALIDITY or from the content: the same bytes, or the same header fields and body with only transport
 * fields added (proof()). The Message-ID, subject, recipients or time alone never identify a copy.
 */
class Mail_Service_SentCopy
{
	public const ATTEMPTS = 3;
	public const PER_RUN = 20;
	// Messages with the Message-ID compared at most; more leave the copy unclear.
	public const CANDIDATES = 10;
	// Header fields a mail server may add to its own copy of a sent message: trace and transport fields, the Bcc field
	// of the submitting client and fields of local mail stores.
	private const ADDED = '/^(?:received|return-path|delivered-to|envelope-to|x-original-to|bcc|dkim-signature|arc-[a-z-]+|authentication-results|received-spf|status|x-status|x-keywords|x-uid|content-length|lines|x-[a-z0-9-]+)$/D';
	// Size the added fields may have at most.
	private const ADDED_BYTES = 65536;

	private Zend_Db_Adapter_Abstract $db;

	public function __construct(Zend_Db_Adapter_Abstract $db) { $this->db = $db; }

	/**
	 * Target folder name of a mailbox: the explicitly chosen one, otherwise the verified \Sent folder; null when none or
	 * when the server marks several (no choice by chance).
	 */
	public static function folder(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId, ?int $folderId): ?string
	{
		$names = $folderId !== null
			? $db->fetchCol('SELECT name FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND id = ? AND selectable = 1 AND serverremoved IS NULL AND name <> ?', [$clientId, $mailboxId, $folderId, Mail_Service_Folders::INBOX])
			: $db->fetchCol("SELECT name FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND role = 'sent' AND specialuse = 1 AND selectable = 1 AND serverremoved IS NULL AND name <> ? ORDER BY id LIMIT 2",
				[$clientId, $mailboxId, Mail_Service_Folders::INBOX]);
		return count($names) === 1 ? (string)$names[0] : null;
	}

	/** The account of a mailbox a copy is planned for (mailsend.copybinding); any change of it stops older copies. */
	public static function binding(array $mailbox): string
	{
		return hash('sha256', json_encode([(int)$mailbox['clientid'], (int)$mailbox['id'], (string)$mailbox['type'], (int)($mailbox['owneruserid'] ?? 0), strtolower((string)$mailbox['address']),
			strtolower((string)$mailbox['imaphost']), (int)$mailbox['imapport'], (string)$mailbox['imapsecurity'], (string)$mailbox['imapuser']], JSON_THROW_ON_ERROR));
	}

	/** Copies due for a mailbox (counted for the worker's due check). */
	public static function due(Zend_Db_Adapter_Abstract $db, int $clientId, int $mailboxId): bool
	{
		return (bool)$db->fetchOne("SELECT 1 FROM mailsend WHERE copystate IN ('pending', 'append') AND clientid = ? AND copymailboxid = ? LIMIT 1", [$clientId, $mailboxId]);
	}

	/** Writes and reconciles the due copies of a mailbox over its open connection; $mailbox is its current row. Returns counters only. */
	public function run(DEEC_Mail_Imap $imap, array $mailbox, float $deadline): array
	{
		$counts = ['copied' => 0, 'copyfailed' => 0];
		$clientId = (int)$mailbox['clientid'];
		$rows = $this->db->fetchAll("SELECT id, userid, mailboxid, messageid, copystate, copyfolder, copybinding, copyuidvalidity, copyuidnext, copyattempts, rawpath, rawsize, rawsha256 FROM mailsend"
			. " WHERE copystate IN ('pending', 'append') AND clientid = ? AND copymailboxid = ? AND state IN ('accepted', 'partial') ORDER BY id LIMIT " . self::PER_RUN, [$clientId, (int)$mailbox['id']]);
		foreach ($rows as $row) {
			if (microtime(true) > $deadline - 5) break;
			$where = ['clientid = ?' => $clientId, 'id = ?' => (int)$row['id'], 'copystate = ?' => $row['copystate']];
			$outcome = $this->basis($mailbox, $row);
			// A changed basis after an APPEND began: whether the old account holds the copy cannot be told anymore.
			if ($outcome && $row['copystate'] === 'append') $outcome = ['copystate' => 'unclear'];
			if (!$outcome) try {
				$raw = Mail_Model_Database::read((string)$row['rawpath'], (int)$row['rawsize'], (string)$row['rawsha256']);
				$state = $imap->examine((string)$row['copyfolder']);
				if ($row['copystate'] === 'append' && ($row['copyuidvalidity'] === null || (int)$state['uidvalidity'] !== (int)$row['copyuidvalidity'])) $outcome = ['copystate' => 'unclear'];
				else {
					$found = $this->locate($imap, $mailbox, $row, (int)$state['uidvalidity'], $raw, $deadline);
					if ($found === 'incomplete') continue;
					if (is_int($found)) $outcome = ['copystate' => 'done', 'copyuidvalidity' => (int)$state['uidvalidity'], 'copyuid' => $found];
					elseif ($found === 'ambiguous') $outcome = ['copystate' => 'unclear'];
					elseif ($row['copystate'] === 'append') $outcome = ['copystate' => (int)$row['copyattempts'] >= self::ATTEMPTS ? 'failed' : 'pending'];
					else $outcome = $this->append($imap, $mailbox, $row, $state, $raw, $where, $deadline);
				}
			} catch (DEEC_Mail_ImapException $exception) {
				// An interrupted APPEND stays 'append' and is reconciled with the next run; the connection is gone.
				if ($exception->category() !== 'folder') throw $exception;
				$outcome = ['copystate' => 'failed'];
			} catch (RuntimeException $exception) {
				$outcome = ['copystate' => 'failed'];
			}
			// Still open after an APPEND without a usable answer: searched again with the next run.
			if ($outcome['copystate'] === 'append') continue;
			$this->db->update('mailsend', $outcome + ['copychanged' => gmdate('Y-m-d H:i:s')], $where);
			$counts[$outcome['copystate'] === 'done' ? 'copied' : 'copyfailed'] += in_array($outcome['copystate'], ['done', 'failed', 'unclear'], true) ? 1 : 0;
		}
		return $counts;
	}

	/** Null when the copy may still be written as planned, otherwise its final state (missing, skipped). */
	private function basis(array $mailbox, array $row): ?array
	{
		if ($row['copyfolder'] === null) return ['copystate' => 'missing'];
		$clientId = (int)$mailbox['clientid'];
		$author = (int)$row['userid'];
		$allowed = (int)$mailbox['sentcopy'] === 1 && $row['copybinding'] !== null && hash_equals((string)$row['copybinding'], self::binding($mailbox))
			&& self::folder($this->db, $clientId, (int)$mailbox['id'], $mailbox['sentfolderid'] !== null ? (int)$mailbox['sentfolderid'] : null) === $row['copyfolder']
			&& $this->db->fetchOne('SELECT 1 FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$author, $clientId])
			// The author's own personal mailbox, or the shared mailbox the message was sent from while the author may still send from it.
			&& ($mailbox['type'] === 'personal' ? (int)$mailbox['owneruserid'] === $author && ($row['mailboxid'] === null || (int)$row['mailboxid'] === (int)$mailbox['id'])
				: (int)$row['mailboxid'] === (int)$mailbox['id'] && $this->db->fetchOne('SELECT 1 FROM mailboxuser WHERE clientid = ? AND mailboxid = ? AND userid = ? AND cansend = 1', [$clientId, (int)$mailbox['id'], $author]));
		return $allowed ? null : ['copystate' => 'skipped'];
	}

	/** One APPEND, recorded before it begins; the outcome or 'append' while it cannot be told. */
	private function append(DEEC_Mail_Imap $imap, array $mailbox, array $row, array $state, string $raw, array &$where, float $deadline): array
	{
		$attempts = (int)$row['copyattempts'] + 1;
		$this->db->update('mailsend', ['copystate' => 'append', 'copyuidvalidity' => $state['uidvalidity'], 'copyuidnext' => $state['uidnext'], 'copyattempts' => $attempts, 'copychanged' => gmdate('Y-m-d H:i:s')], $where);
		$where['copystate = ?'] = 'append';
		$result = $imap->append((string)$row['copyfolder'], $raw);
		if ($result === null) return ['copystate' => $attempts >= self::ATTEMPTS ? 'failed' : 'pending'];
		if ($result && $result[0] === (int)$state['uidvalidity']) return ['copystate' => 'done', 'copyuid' => $result[1]];
		// Stored without a usable location: found by its content, or searched again with the next run.
		$current = $imap->examine((string)$row['copyfolder']);
		if ((int)$current['uidvalidity'] !== (int)$state['uidvalidity']) return ['copystate' => 'unclear'];
		$found = $this->locate($imap, $mailbox, ['copyattempts' => $attempts] + $row, (int)$state['uidvalidity'], $raw, $deadline);
		return is_int($found) ? ['copystate' => 'done', 'copyuid' => $found] : ['copystate' => $found === 'ambiguous' ? 'unclear' : 'append'];
	}

	/**
	 * Searches the opened folder for the message: the UID of the one copy proven by its content, 'none' when the folder
	 * holds no message with this Message-ID, 'ambiguous' for several copies, messages with this Message-ID whose content
	 * differs, too many of them or a refused search, 'incomplete' when the time budget ended first. Messages of the
	 * mailbox stored in DEWAWI are compared locally; others are read from the server.
	 * @return int|string
	 */
	private function locate(DEEC_Mail_Imap $imap, array $mailbox, array $row, int $uidValidity, string $raw, float $deadline)
	{
		$messageId = (string)$row['messageid'];
		if (!preg_match('/^' . DEEC_Mail_Imap::MESSAGE_ID . '$/D', $messageId)) return 'ambiguous';
		$uids = $imap->messageId($messageId);
		// A server that refuses the search cannot show that the folder holds no copy.
		if ($uids === null) return 'ambiguous';
		if (!$uids) return 'none';
		if (count($uids) > self::CANDIDATES) return 'ambiguous';
		$local = [];
		foreach ($this->db->fetchAll('SELECT uid, rawpath, rawsize, rawsha256 FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND uid IN (' . implode(',', $uids) . ')',
			[(int)$mailbox['clientid'], (int)$mailbox['id'], (string)$row['copyfolder'], $uidValidity]) as $message) $local[(int)$message['uid']] = $message;
		$sizes = $imap->metadata(array_values(array_diff($uids, array_keys($local))));
		$same = $proven = $other = [];
		foreach ($uids as $uid) {
			if (microtime(true) > $deadline - 5) return 'incomplete';
			if (isset($local[$uid])) {
				$content = hash_equals((string)$local[$uid]['rawsha256'], (string)$row['rawsha256']) ? $raw
					: Mail_Model_Database::read((string)$local[$uid]['rawpath'], (int)$local[$uid]['rawsize'], (string)$local[$uid]['rawsha256']);
			} else {
				// Gone since the search: not a copy any more.
				if (!isset($sizes[$uid])) continue;
				if ($sizes[$uid]['size'] < strlen($raw) - self::ADDED_BYTES || $sizes[$uid]['size'] > strlen($raw) + self::ADDED_BYTES) { $other[] = $uid; continue; }
				$content = $imap->body($uid);
			}
			if (hash_equals((string)$row['rawsha256'], hash('sha256', $content))) $same[] = $uid;
			elseif (self::proof($raw, $content)) $proven[] = $uid;
			else $other[] = $uid;
		}
		// The exact bytes first: an own APPEND next to a copy the provider stored later is the one written.
		foreach ([$same, $proven] as $found) {
			if (count($found) > 1) return 'ambiguous';
			if ($found) return $this->claimed((int)$mailbox['clientid'], (int)$mailbox['id'], (int)$row['id'], (string)$row['copyfolder'], $uidValidity, $found[0]) ? 'ambiguous' : $found[0];
		}
		return $other ? 'ambiguous' : 'none';
	}

	// Whether another attempt already owns this location.
	private function claimed(int $clientId, int $mailboxId, int $id, string $folder, int $uidValidity, int $uid): bool
	{
		return (bool)$this->db->fetchOne("SELECT 1 FROM mailsend WHERE clientid = ? AND copymailboxid = ? AND copyfolder = ? AND copyuidvalidity = ? AND copyuid = ? AND copystate = 'done' AND id <> ?",
			[$clientId, $mailboxId, $folder, $uidValidity, $uid, $id]);
	}

	/**
	 * Whether $copy is the sent message $raw as a mail server stored it: the same body bytes, every header field of
	 * $raw unchanged (unfolded, case of the name and runs of white space aside) and only fields added that a server
	 * adds in transport (ADDED), such as Received or the Bcc field of the submitting client.
	 */
	public static function proof(string $raw, string $copy): bool
	{
		[$head, $body] = self::split($raw);
		[$copyHead, $copyBody] = self::split($copy);
		if ($head === null || $copyHead === null || $body !== $copyBody) return false;
		$fields = self::fields($copyHead);
		$own = self::fields($head);
		if ($own === null || $fields === null) return false;
		foreach ($own as $field) {
			$index = array_search($field, $fields, true);
			if ($index === false) return false;
			unset($fields[$index]);
		}
		foreach ($fields as $field) if (!preg_match(self::ADDED, strstr($field, ':', true))) return false;
		return true;
	}

	private static function split(string $message): array
	{
		$end = strpos($message, "\r\n\r\n");
		return $end === false ? [null, null] : [substr($message, 0, $end), substr($message, $end + 4)];
	}

	// Header fields as "name:value" with the name in lower case and white space runs of the value as one space; null when malformed.
	private static function fields(string $head): ?array
	{
		$fields = [];
		foreach (preg_split('/\r\n(?![ \t])/', $head) as $line) {
			if (!preg_match('/^([!-9;-~]+)[ \t]*:(.*)$/sD', $line, $match)) return null;
			$fields[] = strtolower($match[1]) . ':' . trim(preg_replace('/\s+/', ' ', $match[2]));
		}
		return $fields;
	}

	/**
	 * Links stored copies (imported from the Sent folder) to their attempts by mailbox, folder, UIDVALIDITY and UID, and
	 * gives the copy those ERP assignments of the sent message its author may make now (Mail_Service_Links rules, checked
	 * with the author's access): the edit right on the copy (membership, edit permission, no other responsible colleague)
	 * and each target's view permission and tenant. The send permission alone never creates an assignment the colleagues
	 * share; assignments left out stay with the author's own sent message.
	 */
	public function match(int $clientId, int $mailboxId): int
	{
		$rows = $this->db->fetchAll("SELECT s.id, m.id AS messageid, s.userid FROM mailsend s JOIN mailmessage m ON m.clientid = s.clientid AND m.mailboxid = s.copymailboxid AND m.folder = s.copyfolder"
			. " AND m.uidvalidity = s.copyuidvalidity AND m.uid = s.copyuid WHERE s.clientid = ? AND s.copymailboxid = ? AND s.copystate = 'done' AND s.mailmessageid IS NULL LIMIT 200", [$clientId, $mailboxId]);
		foreach ($rows as $row) {
			$stored = $this->db->fetchAll('SELECT targettype, targetclientid, targetid FROM mailsendlink WHERE clientid = ? AND mailsendid = ?', [$clientId, (int)$row['id']]);
			$allowed = $stored ? DEEC_Mail_Access::actAs($clientId, (int)$row['userid'], function () use ($row, $stored): array {
				$links = new Mail_Service_Links($this->db);
				try { if (!$links->access((int)$row['messageid'])['canlink']) return []; } catch (RuntimeException $exception) { return []; }
				return $links->targets(array_map(fn(array $link) => [$link['targettype'], (int)$link['targetclientid'], (int)$link['targetid']], $stored));
			}) ?? [] : [];
			$this->db->beginTransaction();
			try {
				$now = gmdate('Y-m-d H:i:s');
				$this->db->update('mailsend', ['mailmessageid' => (int)$row['messageid']], ['clientid = ?' => $clientId, 'id = ?' => (int)$row['id'], 'mailmessageid IS NULL']);
				foreach ($stored as $link) {
					if (!isset($allowed[$link['targettype'] . ':' . (int)$link['targetid']])) continue;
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
