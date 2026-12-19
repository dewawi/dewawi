<?php

/**
 * Sending one draft revision of the author (Mail_Service_Compose). Every revision is sent at most once: the attempt is
 * reserved in a short transaction (unique per tenant, draft and revision), the message is handed over without any open
 * transaction, and its outcome is recorded afterwards. A repeated request for the same revision returns the known
 * attempt. Nothing is retried automatically.
 *
 * States: reserved (prepared, not yet at the server), handoff (connection to the server started), accepted (the server
 * took the message for all recipients), partial (for some), rejected and failed (nothing delivered: the draft is
 * editable again), blocked (stopped before SMTP: rights, suppression list, invalid data) and unclear (the server may
 * have taken it: check before sending again). An attempt left in reserved or handoff by an aborted request settles to
 * failed or unclear after STALE seconds.
 */
class Mail_Service_Send
{
	public const SENT = ['accepted', 'partial'];
	public const RUNNING = ['reserved', 'handoff'];
	public const RECENT_PAGE = 20;
	public const STALE = 900;
	public const TIMEOUT = 60;

	private Mail_Service_Compose $compose;
	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;

	public function __construct(Mail_Service_Compose $compose)
	{
		$this->compose = $compose;
		$this->db = $compose->db();
		$this->clientId = $compose->clientId();
		$this->userId = $compose->userId();
	}

	/**
	 * Sends the draft exactly as stored in $revision (the version shown to the author). With $followup the author
	 * confirmed to answer again although somebody answered the message after the draft was started.
	 * @return array the attempt (status())
	 * @throws RuntimeException 404, 403, 409 MAIL_DRAFT_CONFLICT / MAIL_REPLY_*, 410; DomainException with a message key
	 */
	public function send(int $draftId, int $revision, bool $followup = false): array
	{
		// The draft first: a parallel request that reserved this revision meanwhile closed it and its attempt is already visible.
		$draft = $this->compose->draft($draftId);
		$known = $this->db->fetchOne('SELECT id FROM mailsend WHERE clientid = ? AND draftid = ? AND revision = ? AND userid = ?', [$this->clientId, $draftId, $revision, $this->userId]);
		if ($known !== false) return $this->status((int)$known);
		if ($draft['state'] !== 'open') throw new RuntimeException('MAIL_DRAFT_CLOSED', 410);
		if ((int)$draft['revision'] !== $revision) throw new RuntimeException('MAIL_DRAFT_CONFLICT', 409);
		$message = $this->prepare($draft);
		$send = $this->reserve($draft, $message, $followup);
		return isset($send['known']) ? $this->status($send['known']) : $this->deliver($send, $message);
	}

	/**
	 * Everything the message consists of, checked and read before the reservation: sender and its SMTP account,
	 * recipients, subject, content, attachments (their bytes, compared with the draft) and the conversation headers.
	 */
	private function prepare(array $draft): array
	{
		$source = $draft['sourceid'] !== null ? $this->compose->source((int)$draft['sourceid']) : null;
		$identity = null;
		foreach ($this->compose->allowed((string)$draft['kind'], $source) as $candidate) if ($candidate['key'] === Mail_Service_Compose::identityKey($draft)) $identity = $candidate;
		// The sender was withdrawn while writing: the draft stays, another sender is never chosen in its place.
		if (!$identity) throw new DomainException('MAIL_SENDER_SEND_DENIED');
		if ($identity['problem'] !== null) throw new DomainException(Mail_Service_Compose::problemKey($identity['problem']));
		$fields = [];
		$seen = [];
		foreach (['recipients', 'cc', 'bcc'] as $field) {
			[$valid, $invalid] = Mail_Service_Compose::addresses((string)$draft[$field]);
			if ($invalid) throw new DomainException('MAIL_COMPOSE_ADDRESS_INVALID');
			// An address in several fields is sent once, in the first one.
			$fields[$field] = array_values(array_diff($valid, $seen));
			$seen = array_merge($seen, $fields[$field]);
		}
		if (!$seen) throw new DomainException('MAIL_COMPOSE_NO_RECIPIENT');
		if (count($seen) > Mail_Service_Compose::MAX_RECIPIENTS) throw new DomainException('MAIL_COMPOSE_TOO_MANY_RECIPIENTS');
		$subject = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string)$draft['subject']));
		if (mb_strlen($subject, 'UTF-8') > Mail_Service_Compose::MAX_SUBJECT) throw new DomainException('MAIL_COMPOSE_SUBJECT_TOO_LONG');
		$html = trim(DEEC_Mail_Html::sanitize((string)$draft['body'])['html']);
		$attachments = [];
		$documents = null;
		foreach ($draft['files'] as $file) {
			if ($file['knowledgefileid'] !== null) {
				// A document of the tenant's store: still readable and released for sending by the author, valid today, the
				// version and the revision of its decisions the author attached, its stored bytes unchanged; never another version.
				$documents ??= new Application_Service_Documents($this->db, $this->clientId, $this->userId);
				$checked = $documents->sendable((int)$file['knowledgefileid'], (int)$file['knowledgerevision'], true);
				if ($checked['state'] !== 'ok') throw new DomainException('MAIL_COMPOSE_DOCUMENT_CHECK');
				$content = $checked['content'];
			} elseif ($file['mailattachmentid'] !== null) {
				// A forwarded part only while the original is still readable and its bytes are unchanged.
				try { $content = (new Mail_Model_Inbox($this->db))->attachment((int)$file['mailattachmentid'])['content']; }
				catch (RuntimeException $exception) { throw new DomainException('MAIL_COMPOSE_ATTACHMENT_CHANGED'); }
			} else {
				try { $content = Mail_Model_Database::read((string)$file['path'], (int)$file['size'], (string)$file['sha256']); }
				catch (RuntimeException $exception) { throw new DomainException('MAIL_COMPOSE_ATTACHMENT_CHANGED'); }
			}
			if (strlen($content) !== (int)$file['size'] || !hash_equals((string)$file['sha256'], hash('sha256', $content))) throw new DomainException('MAIL_COMPOSE_ATTACHMENT_CHANGED');
			$attachments[] = ['name' => $file['filename'], 'content' => $content, 'sha256' => $file['sha256']];
		}
		if (array_sum(array_map(fn(array $file) => strlen($file['content']), $attachments)) > Mail_Service_Compose::MAX_ATTACHMENTS) throw new DomainException('MAIL_COMPOSE_ATTACHMENTS_TOO_LARGE');
		$targets = [];
		if ($draft['targets'] !== null && $draft['targets'] !== '') {
			// Only targets the author may assign now, with a sender whose copy may carry them (never by the send permission alone).
			if (!$this->compose->linkable($identity['mailboxid'])) throw new DomainException('MAIL_COMPOSE_TARGET_DENIED');
			$links = new Mail_Service_Links($this->db);
			$keys = Mail_Service_Links::keys(explode(',', (string)$draft['targets']));
			$visible = $links->targets(array_map(fn(array $key) => [$key[0], $links->owner($key[0]), $key[1]], $keys));
			if (count($visible) !== count($keys)) throw new DomainException('MAIL_COMPOSE_TARGET_INVALID');
			foreach ($keys as $key) $targets[] = [$key[0], $links->owner($key[0]), $key[1]];
		}
		[$inReplyTo, $references] = $source && $draft['kind'] !== 'forward' ? self::references($source) : [null, []];
		try { $smtp = $identity['mailboxid'] === null ? $this->personalSmtp() : Mail_Service_Compose::senderSmtp($this->db, $this->mailbox((int)$identity['mailboxid'])); }
		catch (DomainException $exception) { throw str_starts_with($exception->getMessage(), 'MAIL_') ? $exception : new DomainException(Mail_Service_Compose::problemKey($exception->getMessage())); }
		$domain = substr($identity['address'], strrpos($identity['address'], '@') + 1);
		return ['identity' => $identity, 'smtp' => $smtp + ['timeout' => self::TIMEOUT], 'to' => $fields['recipients'], 'cc' => $fields['cc'], 'bcc' => $fields['bcc'], 'subject' => $subject,
			'html' => $html, 'text' => self::text($html), 'attachments' => $attachments, 'targets' => $targets, 'source' => $source, 'inreplyto' => $inReplyTo, 'references' => $references,
			'messageid' => bin2hex(random_bytes(16)) . '@' . (preg_match('/^[a-z0-9.-]{1,253}$/D', $domain) ? $domain : 'dewawi.invalid')];
	}

	private function personalSmtp(): array
	{
		$user = $this->db->fetchRow('SELECT id, clientid, smtphost, smtpauth, smtpsecure, smtpuser, smtppass, smtpcredential FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$this->userId, $this->clientId]);
		try { $smtp = $user ? DEEC_Mail_Smtp::config('user', $user) : null; }
		catch (DomainException | InvalidArgumentException $exception) { throw new DomainException('MAIL_SENDER_REAUTHORIZE'); }
		catch (RuntimeException $exception) { throw new DomainException('MAIL_SENDER_UNAVAILABLE'); }
		if (!$smtp) throw new DomainException('MAIL_SENDER_MISSING');
		return $smtp;
	}

	// The mailbox of a sender: a shared one, or an own personal one (further personal sender).
	private function mailbox(int $id): array
	{
		return $this->db->fetchRow("SELECT * FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0 AND (type = 'shared' OR (type = 'personal' AND owneruserid = ?))", [$this->clientId, $id, $this->userId])
			?: throw new RuntimeException('MAIL_COMPOSE_DENIED', 403);
	}

	/**
	 * In-Reply-To and References of an answer, from the stored (parsed, verified) IDs of the source only: its References,
	 * its In-Reply-To when missing there, then its own Message-ID. A long chain keeps the first and the newest IDs.
	 * @return array{0: ?string, 1: list<string>}
	 */
	public static function references(array $source): array
	{
		$id = fn($value) => is_string($value) && preg_match('/^[!-;=?-~]{1,250}$/D', $value) && str_contains($value, '@') ? $value : null;
		$own = $id($source['messageid'] ?? null);
		if ($own === null) return [null, []];
		$chain = array_values(array_filter(array_map($id, explode(' ', (string)($source['threadreferences'] ?? '')))));
		if (($parent = $id($source['inreplyto'] ?? null)) && !in_array($parent, $chain, true)) $chain[] = $parent;
		$chain = array_values(array_unique(array_merge(array_diff($chain, [$own]), [$own])));
		while (count($chain) > 2 && strlen('<' . implode('> <', $chain) . '>') > Mail_Service_Compose::MAX_REFERENCES) array_splice($chain, 1, 1);
		return [$own, $chain];
	}

	/** Plain text alternative of the HTML content (RFC 2046 multipart/alternative). */
	public static function text(string $html): string
	{
		$text = preg_replace(['~<br\s*/?>~i', '~</(p|div|li|tr|h[1-6]|blockquote)>~i', '~<li[^>]*>~i'], ["\n", "\n", '- '], $html);
		$text = html_entity_decode(strip_tags((string)$text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return trim((string)preg_replace(["/[ \t]+\n/", "/\n{3,}/"], ["\n", "\n\n"], $text));
	}

	/**
	 * Reserves the attempt: the draft must still be open in this revision, and an answer must not collide with another
	 * answer to the same message (row lock on the message serializes them). Stores the message (emailmessage), the
	 * attempt and its ERP assignments in one short transaction; no network access happens inside it.
	 */
	private function reserve(array $draft, array $message, bool $followup): array
	{
		$source = $message['source'];
		$copy = $this->copyTarget($message['identity']);
		$fingerprint = hash('sha256', json_encode([$message['identity']['key'], $message['identity']['address'], $message['identity']['name'], array_diff_key($message['smtp'], ['password' => 1]),
			$message['to'], $message['cc'], $message['bcc'], $message['subject'], $message['html'], $message['text'], array_column($message['attachments'], 'sha256'), $message['inreplyto'],
			$message['references'], $draft['kind'], $draft['sourceid'], $message['targets']], JSON_THROW_ON_ERROR));
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			// Locked by the tenant key as every change of a draft is (Mail_Service_Compose::revise()), then the row: with the row
			// alone, an autosave holding the key while waiting for the row deadlocked with the key check of the attempt below.
			$locked = $this->db->fetchRow('SELECT state, revision, sourceseen FROM maildraft FORCE INDEX (client_id) WHERE clientid = ? AND id = ? AND userid = ? FOR UPDATE', [$this->clientId, (int)$draft['id'], $this->userId]);
			// A second request for the same revision (double click, second window) waited for the first one: its attempt is the answer.
			$known = $this->db->fetchOne('SELECT id FROM mailsend WHERE clientid = ? AND draftid = ? AND revision = ?', [$this->clientId, (int)$draft['id'], (int)$draft['revision']]);
			if ($known !== false) { $this->db->commit(); return ['known' => (int)$known]; }
			if (!$locked || $locked['state'] !== 'open' || (int)$locked['revision'] !== (int)$draft['revision']) throw new RuntimeException($locked && $locked['state'] === 'open' ? 'MAIL_DRAFT_CONFLICT' : 'MAIL_DRAFT_CLOSED', $locked && $locked['state'] === 'open' ? 409 : 410);
			if ($source && $draft['kind'] !== 'forward') $this->coordinate($source, (int)$locked['sourceseen'], $followup);
			// Correspondence the author writes (DEEC_Emailsuppression::correspondence()): proven by this attempt, never chosen in the form.
			$email = DEEC_Email::prepareMessageData(['purpose' => 'correspondence', 'senderclientid' => $this->clientId, 'module' => 'mail', 'controller' => 'compose', 'sender' => $message['identity']['address'],
				'recipient' => '', 'cc' => $message['cc'], 'bcc' => $message['bcc'], 'subject' => $message['subject'], 'body' => $message['html']]);
			// A message to Cc or Bcc only has no To address.
			$email['recipient'] = implode(',', $message['to']);
			$this->db->insert('emailmessage', $email + ['clientid' => $this->clientId, 'messagesentby' => $this->userId, 'deleted' => 0]);
			$emailId = (int)$this->db->lastInsertId();
			$this->db->insert('mailsend', ['clientid' => $this->clientId, 'userid' => $this->userId, 'draftid' => (int)$draft['id'], 'revision' => (int)$draft['revision'], 'fingerprint' => $fingerprint,
				'mailboxid' => $message['identity']['mailboxid'], 'kind' => $draft['kind'], 'sourceid' => $draft['sourceid'], 'emailmessageid' => $emailId, 'state' => 'reserved', 'messageid' => $message['messageid'],
				'copystate' => $copy ? 'wait' : null, 'copymailboxid' => $copy['mailboxid'] ?? null, 'copyfolder' => $copy['folder'] ?? null, 'copybinding' => $copy['binding'] ?? null,
				'created' => $now]);
			$sendId = (int)$this->db->lastInsertId();
			foreach ($message['targets'] as [$type, $owner, $target]) $this->db->insert('mailsendlink', ['clientid' => $this->clientId, 'mailsendid' => $sendId, 'targettype' => $type, 'targetclientid' => $owner,
				'targetid' => $target, 'created' => $now, 'createdby' => $this->userId]);
			$this->db->update('maildraft', ['state' => 'sending', 'modified' => $now], ['clientid = ?' => $this->clientId, 'id = ?' => (int)$draft['id']]);
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			// A parallel request reserved the same revision first: its attempt is the answer.
			if ($exception instanceof Zend_Db_Exception && ($known = $this->db->fetchOne('SELECT id FROM mailsend WHERE clientid = ? AND draftid = ? AND revision = ?', [$this->clientId, (int)$draft['id'], (int)$draft['revision']])) !== false)
				return ['known' => (int)$known];
			throw $exception;
		}
		return ['id' => $sendId, 'emailmessageid' => $emailId, 'draftid' => (int)$draft['id']];
	}

	/**
	 * Answers to one message are coordinated on the locked message row: no answer while another one is being sent; an
	 * answer given after this draft was started needs the author's explicit follow-up; in a shared mailbox a request an
	 * active colleague is responsible for can only be answered by that colleague (others take it over first, which
	 * needs the edit permission).
	 */
	private function coordinate(array $source, int $seen, bool $followup): void
	{
		$message = $this->db->fetchRow('SELECT m.id, m.workstate, m.workuserid, b.type FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid WHERE m.clientid = ? AND m.id = ? FOR UPDATE',
			[$this->clientId, (int)$source['id']]);
		if (!$message) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$answers = $this->db->fetchAll("SELECT id, userid, state FROM mailsend WHERE clientid = ? AND sourceid = ? AND kind IN ('reply', 'replyall') AND (state IN ('reserved', 'handoff', 'accepted', 'partial', 'unclear'))",
			[$this->clientId, (int)$source['id']]);
		foreach ($answers as $answer) if (in_array($answer['state'], self::RUNNING, true)) throw new RuntimeException('MAIL_REPLY_RUNNING', 409);
		foreach ($answers as $answer) if ((int)$answer['id'] > $seen && !$followup) throw new RuntimeException('MAIL_REPLY_EXISTS', 409);
		if ($message['type'] === 'shared' && $message['workstate'] === 'progress' && (int)$message['workuserid'] !== $this->userId
			&& $this->db->fetchOne('SELECT 1 FROM mailboxuser e JOIN user u ON u.id = e.userid AND u.clientid = e.clientid AND u.activated = 1 AND u.deleted = 0 WHERE e.clientid = ? AND e.mailboxid = ? AND e.userid = ? AND e.canwork = 1',
				[$this->clientId, (int)$source['mailboxid'], (int)$message['workuserid']])) throw new RuntimeException('MAIL_REPLY_RESPONSIBLE', 409);
	}

	/**
	 * Where a copy goes on the mail server, decided when sending: the sender's mailbox (shared or a further personal
	 * sender with IMAP connection), or for the profile's account the author's personal mailbox with the same address, when its owner or administrator switched the copy on; the folder
	 * chosen explicitly or the one the server marks as Sent (special use), never the INBOX; with the account it was
	 * planned for (Mail_Service_SentCopy::binding()), which the worker checks again before writing.
	 */
	private function copyTarget(array $identity): ?array
	{
		$mailbox = $identity['mailboxid'] !== null
			? $this->db->fetchRow('SELECT * FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0 AND sentcopy = 1 AND imaphost IS NOT NULL', [$this->clientId, (int)$identity['mailboxid']])
			: $this->db->fetchRow("SELECT * FROM mailbox WHERE clientid = ? AND type = 'personal' AND owneruserid = ? AND deleted = 0 AND sentcopy = 1 AND imaphost IS NOT NULL AND LOWER(address) = ? ORDER BY id LIMIT 1",
				[$this->clientId, $this->userId, $identity['address']]);
		if (!$mailbox) return null;
		return ['mailboxid' => (int)$mailbox['id'], 'folder' => Mail_Service_SentCopy::folder($this->db, $this->clientId, (int)$mailbox['id'], $mailbox['sentfolderid'] !== null ? (int)$mailbox['sentfolderid'] : null),
			'binding' => Mail_Service_SentCopy::binding($mailbox)];
	}

	// Hands the reserved message over and records the outcome; the draft is reopened (as a new revision) only when
	// nothing can have reached a recipient.
	private function deliver(array $send, array $message): array
	{
		$id = $send['id'];
		$storage = null;
		$prepared = function (string $mime, string $messageId) use ($id, $message, &$storage): void {
			if ($messageId !== '<' . $message['messageid'] . '>' || strlen($mime) > Mail_Service_Compose::MAX_MIME) throw new DomainException('MAIL_COMPOSE_TOO_LARGE');
			$sha256 = hash('sha256', $mime);
			$path = Mail_Model_Database::sendPath($this->clientId, $sha256);
			try { Mail_Model_Database::store($path, $mime, $sha256); }
			catch (Throwable $exception) { $storage = $exception; throw $exception; }
			$this->db->update('mailsend', ['rawpath' => $path, 'rawsize' => strlen($mime), 'rawsha256' => $sha256], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
		};
		$handoff = function () use ($id): void {
			if (!$this->db->update('mailsend', ['state' => 'handoff', 'handoff' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => $this->clientId, 'id = ?' => $id, 'state = ?' => 'reserved'])) throw new RuntimeException('Send attempt changed');
		};
		$headers = $message['inreplyto'] !== null ? ['In-Reply-To' => '<' . $message['inreplyto'] . '>', 'References' => '<' . implode('> <', $message['references']) . '>'] : [];
		try {
			$result = DEEC_Email::sendMessage($message['smtp'], ['fromEmail' => $message['identity']['address'], 'fromName' => $message['identity']['name'], 'to' => $message['to'], 'cc' => $message['cc'],
				'bcc' => $message['bcc'], 'subject' => $message['subject'], 'body' => $message['html'], 'altBody' => $message['text'], 'attachments' => $message['attachments'], 'headers' => $headers,
				'emailmessageId' => $send['emailmessageid'], 'messageId' => '<' . $message['messageid'] . '>', 'xMailer' => ' '],
				['clientid' => $this->clientId, 'connection' => $this->db, 'evidence' => true, 'prepared' => $prepared, 'handoff' => $handoff]);
		} catch (Throwable $exception) {
			error_log('Mail send ' . $id . ' stopped before transport: ' . get_class($exception));
			$result = ['sent' => false, 'blocked' => true, 'error' => 'MESSAGES_EMAIL_BLOCKED_CONTEXT'];
		}
		$state = $result['transport']['state'] ?? (!empty($result['blocked']) ? 'blocked' : 'failed');
		// The message as sent could not be stored (files/mail): nothing was handed over, and the author is told so.
		if ($storage) error_log('Mail send ' . $id . ' stopped before transport: storage (' . get_class($storage) . ')');
		$error = $state === 'accepted' ? null : ($storage ? 'MAIL_SEND_STORAGE' : (!empty($result['blocked']) ? DEEC_Emailsuppression::blockedMessageKey((string)$result['error']) : 'MAIL_SEND_' . strtoupper($state)));
		$this->finish($id, (int)$send['draftid'], $state, $error, $result['transport']['rejected'] ?? []);
		return $this->status($id);
	}

	// Records the outcome once (only from reserved or handoff), then the follow-up steps.
	private function finish(int $id, int $draftId, string $state, ?string $error, array $rejected): void
	{
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			$changed = $this->db->update('mailsend', ['state' => $state, 'error' => $error, 'rejected' => $rejected ? json_encode(array_values($rejected), JSON_THROW_ON_ERROR) : null, 'finished' => $now,
				'copystate' => new Zend_Db_Expr(in_array($state, self::SENT, true) ? "IF(copystate = 'wait', 'pending', copystate)" : "IF(copystate = 'wait', NULL, copystate)")],
				['clientid = ?' => $this->clientId, 'id = ?' => $id, 'state IN (?)' => self::RUNNING]);
			if ($changed) $this->draftAfter($draftId, $state);
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		$this->complete($id);
	}

	// Sent (or possibly sent): the draft is closed for good; nothing reached a recipient: editable again as a new revision.
	private function draftAfter(int $draftId, string $state): void
	{
		$values = in_array($state, ['accepted', 'partial'], true) ? ['state' => 'sent'] : ($state === 'unclear' ? [] : ['state' => 'open', 'revision' => new Zend_Db_Expr('revision + 1')]);
		if ($values) $this->db->update('maildraft', $values + ['modified' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => $this->clientId, 'id = ?' => $draftId, 'state = ?' => 'sending']);
	}

	/**
	 * Follow-up steps after the outcome is recorded; each is repeatable and runs again with the next status view when it
	 * failed: the message's legacy status fields, the copy job (the mailbox becomes due) and removal of the draft's files.
	 */
	public function complete(int $id): void
	{
		$send = $this->db->fetchRow('SELECT s.*, d.state AS draftstate FROM mailsend s JOIN maildraft d ON d.clientid = s.clientid AND d.id = s.draftid WHERE s.clientid = ? AND s.id = ?', [$this->clientId, $id]);
		if (!$send || in_array($send['state'], self::RUNNING, true)) return;
		try {
			$response = in_array($send['state'], self::SENT, true) ? 'sent' : ($send['state'] === 'blocked' ? 'blocked' : ($send['state'] === 'unclear' ? 'unknown' : 'failed'));
			$this->db->update('emailmessage', ['response' => $response, 'messagesent' => $send['finished'], 'messagesentby' => (int)$send['userid']], ['clientid = ?' => $this->clientId, 'id = ?' => (int)$send['emailmessageid'], 'response = ?' => 'pending']);
			if ($send['copystate'] === 'pending') $this->db->update('mailbox', ['nextattempt' => null], ['clientid = ?' => $this->clientId, 'id = ?' => (int)$send['copymailboxid'], 'syncenabled = ?' => 1]);
			// Uploaded files of a partly accepted message stay for a deliberate retry to the refused addresses (again()).
			if ($send['draftstate'] === 'sent' && $send['state'] === 'accepted') {
				$paths = $this->db->fetchCol('SELECT path FROM maildraftfile WHERE clientid = ? AND draftid = ? AND path IS NOT NULL', [$this->clientId, (int)$send['draftid']]);
				if ($paths) {
					$this->db->delete('maildraftfile', ['clientid = ?' => $this->clientId, 'draftid = ?' => (int)$send['draftid'], 'path IS NOT NULL']);
					$this->compose->cleanup((int)$send['draftid'], $paths);
				}
			}
		} catch (Throwable $exception) { error_log('Mail send ' . $id . ' follow-up pending: ' . get_class($exception)); }
	}

	/**
	 * One attempt of the author with its message: only the author sees it (Bcc and rejected addresses included), and for
	 * a shared sender only while still a member. An attempt left unfinished by an aborted request settles here.
	 * @throws RuntimeException 404
	 */
	public function status(int $id): array
	{
		$send = $this->find($id);
		$age = time() - strtotime($send['created'] . ' UTC');
		if (in_array($send['state'], self::RUNNING, true) && $age > self::STALE) {
			$state = $send['state'] === 'reserved' ? 'failed' : 'unclear';
			$this->db->beginTransaction();
			try {
				if ($this->db->update('mailsend', ['state' => $state, 'error' => 'MAIL_SEND_' . strtoupper($state), 'finished' => gmdate('Y-m-d H:i:s'), 'copystate' => new Zend_Db_Expr("IF(copystate = 'wait', NULL, copystate)")],
					['clientid = ?' => $this->clientId, 'id = ?' => $id, 'state = ?' => $send['state']])) $this->draftAfter((int)$send['draftid'], $state);
				$this->db->commit();
			} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
			$send = $this->find($id);
		}
		if (!in_array($send['state'], self::RUNNING, true) && ($send['response'] === 'pending' || $send['copystate'] === 'pending' || $send['draftstate'] === 'sent')) $this->complete($id);
		$send['rejected'] = $send['rejected'] !== null ? (array)json_decode($send['rejected'], true) : [];
		foreach (['recipient', 'cc', 'bcc'] as $field) $send[$field] = array_values(array_filter(explode(',', (string)$send[$field])));
		return $send;
	}

	private function find(int $id): array
	{
		$send = $this->db->fetchRow('SELECT s.*, d.state AS draftstate, d.revision AS draftrevision, e.sender, e.recipient, e.cc, e.bcc, e.subject, e.body, e.response, b.name AS mailbox, f.mailboxid AS copyexists'
			. ' FROM mailsend s JOIN maildraft d ON d.clientid = s.clientid AND d.id = s.draftid JOIN emailmessage e ON e.clientid = s.clientid AND e.id = s.emailmessageid'
			. ' LEFT JOIN mailbox b ON b.clientid = s.clientid AND b.id = s.mailboxid LEFT JOIN mailmessage f ON f.clientid = s.clientid AND f.id = s.mailmessageid'
			. ' WHERE s.clientid = ? AND s.id = ? AND s.userid = ? AND (s.mailboxid IS NULL OR EXISTS (SELECT 1 FROM mailboxuser mu WHERE mu.clientid = s.clientid AND mu.mailboxid = s.mailboxid AND mu.userid = s.userid))',
			[$this->clientId, $id, $this->userId]);
		if (!$send) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $send;
	}

	/**
	 * Allows a copy in Sent the mail server refused again, by the author's explicit choice: only the copy is written
	 * again with the next retrieval, on the same basis (checked by the worker); the message is never sent again.
	 * @throws RuntimeException 404 when the copy was not refused
	 */
	public function copyAgain(int $id): void
	{
		$send = $this->status($id);
		if (!in_array($send['state'], self::SENT, true) || $send['copystate'] !== 'failed') throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->db->update('mailsend', ['copystate' => 'pending', 'copyattempts' => 0, 'copychanged' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => $this->clientId, 'id = ?' => $id, 'copystate = ?' => 'failed']);
		$this->db->update('mailbox', ['nextattempt' => null], ['clientid = ?' => $this->clientId, 'id = ?' => (int)$send['copymailboxid'], 'syncenabled = ?' => 1]);
	}

	// Attempts the author still sees: own ones, of a shared sender only while still a member.
	private const OWN = 's.clientid = ? AND s.userid = ? AND (s.mailboxid IS NULL OR EXISTS (SELECT 1 FROM mailboxuser mu WHERE mu.clientid = s.clientid AND mu.mailboxid = s.mailboxid AND mu.userid = s.userid))';

	/** Attempts of the author, newest first, one page of RECENT_PAGE. */
	public function recent(int $page = 1): array
	{
		return $this->db->fetchAll('SELECT s.id, s.state, s.created, s.kind, e.recipient, e.subject FROM mailsend s JOIN emailmessage e ON e.clientid = s.clientid AND e.id = s.emailmessageid'
			. ' WHERE ' . self::OWN . ' ORDER BY s.id DESC LIMIT ' . self::RECENT_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::RECENT_PAGE, [$this->clientId, $this->userId]);
	}

	public function sentCount(): int
	{
		return (int)$this->db->fetchOne('SELECT COUNT(*) FROM mailsend s WHERE ' . self::OWN, [$this->clientId, $this->userId]);
	}

	/**
	 * Files of a message as it was handed over, read from its protected stored copy (no second file storage); for the
	 * author only, as status(). With $content the bytes too.
	 */
	public function files(int $id, bool $content = false): array
	{
		$send = $this->find($id);
		if ($send['rawpath'] === null) return [];
		if (!hash_equals(Mail_Model_Database::sendPath($this->clientId, (string)$send['rawsha256']), (string)$send['rawpath'])) throw new RuntimeException('MAIL_ORIGINAL_UNAVAILABLE', 404);
		return DEEC_Mail_Parser::parse(Mail_Model_Database::read((string)$send['rawpath'], (int)$send['rawsize'], (string)$send['rawsha256']), $content)['attachments'];
	}

	/**
	 * One file of a sent message by its position; only bytes proven identical to the transmitted ones are delivered.
	 * @throws RuntimeException 404, 409 MAIL_ATTACHMENT_UNVERIFIED
	 */
	public function file(int $id, int $ordering): array
	{
		foreach ($this->files($id, true) as $part) {
			if ($part['ordering'] !== $ordering) continue;
			if (!$part['exact']) throw new RuntimeException('MAIL_ATTACHMENT_UNVERIFIED', 409);
			return ['filename' => $part['filename'], 'content' => $part['content']];
		}
		throw new RuntimeException('MAIL_NOT_FOUND', 404);
	}

	/**
	 * A new draft from an attempt, only by the author's deliberate action: after a partial acceptance for the rejected
	 * recipients only, after an unclear outcome (checked by the author) for the same recipients. Content, sender, source
	 * and assignments are taken over; uploaded attachments are copied into the new draft, documents stay references.
	 */
	public function again(int $id): int
	{
		$send = $this->status($id);
		if (!in_array($send['state'], ['partial', 'unclear'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$draft = $this->compose->draft((int)$send['draftid']);
		$recipients = ['recipients' => (string)$draft['recipients'], 'cc' => (string)$draft['cc'], 'bcc' => (string)$draft['bcc']];
		if ($send['state'] === 'partial') {
			// Each refused address goes back into the field it was sent in (the sent message's normalized To, Cc and Bcc);
			// one whose field cannot be told for sure is never made visible and goes back as Bcc.
			$sent = $this->db->fetchRow('SELECT recipient, cc, bcc FROM emailmessage WHERE clientid = ? AND id = ?', [$this->clientId, (int)$send['emailmessageid']]) ?: [];
			$where = $fields = [];
			foreach (['recipient' => 'recipients', 'cc' => 'cc', 'bcc' => 'bcc'] as $column => $field) foreach (explode(',', (string)($sent[$column] ?? '')) as $address) if (trim($address) !== '') $where[strtolower(trim($address))][$field] = $field;
			foreach ($send['rejected'] as $address) $fields[count($where[strtolower($address)] ?? []) === 1 ? reset($where[strtolower($address)]) : 'bcc'][] = $address;
			$recipients = ['recipients' => implode(', ', $fields['recipients'] ?? []), 'cc' => implode(', ', $fields['cc'] ?? []), 'bcc' => implode(', ', $fields['bcc'] ?? [])];
		}
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			$this->db->insert('maildraft', ['clientid' => $this->clientId, 'userid' => $this->userId, 'mailboxid' => $draft['mailboxid'], 'kind' => $draft['kind'], 'sourceid' => $draft['sourceid'],
				'sourceseen' => (int)$this->db->fetchOne('SELECT COALESCE(MAX(id), 0) FROM mailsend WHERE clientid = ? AND sourceid <=> ?', [$this->clientId, $draft['sourceid']]),
				'subject' => $draft['subject'], 'body' => $draft['body'], 'targets' => $draft['targets'], 'state' => 'open', 'revision' => 1, 'created' => $now, 'modified' => $now] + $recipients);
			$new = (int)$this->db->lastInsertId();
			foreach ($draft['files'] as $file) {
				$path = null;
				if ($file['path'] !== null) {
					$content = Mail_Model_Database::read((string)$file['path'], (int)$file['size'], (string)$file['sha256']);
					Mail_Model_Database::store($path = Mail_Model_Database::draftPath($this->clientId, $new, (string)$file['sha256']), $content, (string)$file['sha256']);
				}
				// A document stays a reference to its version and revision: sending the new draft checks it again.
				$this->db->insert('maildraftfile', ['clientid' => $this->clientId, 'draftid' => $new, 'mailattachmentid' => $file['mailattachmentid'], 'knowledgefileid' => $file['knowledgefileid'],
					'knowledgerevision' => $file['knowledgerevision'], 'filename' => $file['filename'], 'contenttype' => $file['contenttype'],
					'size' => (int)$file['size'], 'sha256' => $file['sha256'], 'path' => $path, 'created' => $now]);
			}
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		return $new;
	}

	/**
	 * Answers to a message for everybody who may read it: who answered (or is answering) and when, without content or
	 * recipients. @return list<array{state: string, userid: int, name: ?string, date: string}>
	 */
	public static function replies(Zend_Db_Adapter_Abstract $db, int $clientId, int $messageId): array
	{
		return $db->fetchAll("SELECT s.state, s.userid, u.name, COALESCE(s.finished, s.created) AS date FROM mailsend s LEFT JOIN user u ON u.id = s.userid AND u.clientid = s.clientid"
			. " WHERE s.clientid = ? AND s.sourceid = ? AND s.kind IN ('reply', 'replyall') AND s.state IN ('reserved', 'handoff', 'accepted', 'partial', 'unclear') ORDER BY s.id DESC LIMIT 5", [$clientId, $messageId]);
	}
}
