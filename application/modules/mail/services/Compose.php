<?php

/**
 * Writing email in the selected (home) tenant: who may send as whom, the private drafts of each author and their
 * attachments. A draft belongs to its author only; it is never an IMAP draft and never visible to colleagues.
 *
 * Senders (identities): "user" is the author's own SMTP account of the profile, the default (free send permission of
 * contacts, contacts/email/send); further personal senders are own personal mailboxes with their own sending account,
 * with or without IMAP connection ("mailbox:N", same permission); a shared mailbox can be used by members with the send
 * permission (mailboxuser.cansend) once an administrator configured its sender (Mail_Service_Mailbox::sender()).
 * Replies and forwards of a message use the sender of the message's mailbox: the shared mailbox; for a personal mailbox
 * its own sender, the profile account when the addresses match, otherwise one the owner chooses deliberately. A sender
 * is never replaced by another one. Every check is repeated when sending (Mail_Service_Send).
 */
class Mail_Service_Compose
{
	public const KINDS = ['new', 'reply', 'replyall', 'forward'];
	public const MAX_RECIPIENTS = 100;
	public const MAX_SUBJECT = 900;
	public const MAX_BODY = 2097152;
	// Words that say something is attached; the same pattern checks the editor's text in the browser (u and i flags).
	public const ATTACHED = '(?<!\\p{L})(?:anbei|anliegend|beigef(?:ü|ue)gt\\p{L}*|im\\s+anhang|in\\s+der\\s+anlage|als\\s+anlage|attached|enclosed|see\\s+attachment)(?!\\p{L})';
	public const MAX_FILES = 20;
	public const MAX_ATTACHMENTS = 15728640;
	// Largest prepared message (MIME, base64 attachments included) the sending code hands over or stores.
	public const MAX_MIME = DEEC_Mail_Imap::MAX_APPEND;
	// Longest References header kept unencoded on one line (RFC 5322 2.1.1, 3.6.4).
	public const MAX_REFERENCES = 900;
	// The key of one message being written (editor field `token`), see claim().
	public const TOKEN = '/^[0-9a-f]{32}$/D';
	public const DRAFTS_PAGE = 100;
	private const PREFIXES = '(?:re|aw|antw|sv|vs|wg|fw|fwd|tr)(?:\[[0-9]+\])?\s*:\s*';

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;
	private DEEC_Permission $permission;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$context = DEEC_Mail_Access::context();
		// Only in the account's own tenant: switched, parent or child tenants never lend their senders or drafts.
		if (!$context) throw new RuntimeException('MAIL_DENIED', 403);
		[$this->clientId, $this->userId] = $context;
		$this->permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		$this->db = $db ?? Mail_Model_Database::adapter();
	}

	public function userId(): int { return $this->userId; }
	public function clientId(): int { return $this->clientId; }
	public function db(): Zend_Db_Adapter_Abstract { return $this->db; }

	/**
	 * The author's personal sender: address and name of the profile's SMTP account, with a problem code when it cannot
	 * be used: permission, missing, reauthorize, unavailable or conflict (the address is the one of a shared mailbox of
	 * the tenant: sending as that mailbox needs its send permission, never the profile).
	 */
	public function personal(): array
	{
		$user = $this->db->fetchRow('SELECT id, clientid, name, smtphost, smtpauth, smtpsecure, smtpuser, smtppass, smtpcredential, emailsender, emailsignature FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0',
			[$this->userId, $this->clientId]) ?: [];
		$address = strtolower((string)DEEC_Filter::email((string)($user['smtpuser'] ?? '')));
		$identity = ['key' => 'user', 'mailboxid' => null, 'address' => $address, 'name' => trim((string)($user['emailsender'] ?? '')) ?: (string)($user['name'] ?? ''),
			'signature' => (string)($user['emailsignature'] ?? ''), 'problem' => null, 'conflict' => null];
		if (!$this->permission->hasActionPermission('contacts', 'contact', 'send')) return ['problem' => 'permission'] + $identity;
		if (!$user || trim((string)$user['smtphost']) === '' || !DEEC_Filter::isValidEmail($address)) return ['problem' => 'missing'] + $identity;
		$conflict = $this->db->fetchOne("SELECT name FROM mailbox WHERE clientid = ? AND deleted = 0 AND type = 'shared' AND (LOWER(address) = ? OR LOWER(sendaddress) = ?) ORDER BY id LIMIT 1",
			[$this->clientId, $address, $address]);
		if ($conflict !== false) return ['problem' => 'conflict', 'conflict' => $conflict] + $identity;
		$state = DEEC_Mail_Smtp::state('user', $user);
		return ['problem' => $state === 'ready' ? null : ($state === 'none' ? 'missing' : $state)] + $identity;
	}

	/** Sender of a shared mailbox for this member, or null when the user is no member. Problem codes: send_denied, sender_missing, sender_reapprove, sender_password. */
	public function shared(int $mailboxId): ?array
	{
		$row = $this->db->fetchRow("SELECT b.*, mu.cansend FROM mailbox b JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id AND mu.userid = ?"
			. " JOIN user u ON u.id = mu.userid AND u.clientid = mu.clientid AND u.activated = 1 AND u.deleted = 0 WHERE b.clientid = ? AND b.id = ? AND b.deleted = 0 AND b.type = 'shared'",
			[$this->userId, $this->clientId, $mailboxId]);
		if (!$row) return null;
		return (int)$row['cansend'] ? $this->mailboxSender($row) : ['problem' => 'send_denied'] + $this->mailboxSender($row);
	}

	/**
	 * Further personal senders of the user: own personal mailboxes with their own sending account, by name. Problem codes
	 * as for the profile (permission, shared_conflict: the address belongs to a shared mailbox) and shared().
	 */
	public function senders(): array
	{
		$list = [];
		foreach ($this->db->fetchAll("SELECT b.* FROM mailbox b JOIN user u ON u.id = b.owneruserid AND u.clientid = b.clientid AND u.activated = 1 AND u.deleted = 0"
			. " WHERE b.clientid = ? AND b.owneruserid = ? AND b.type = 'personal' AND b.deleted = 0 AND b.sendmode = 'own' ORDER BY b.name, b.id", [$this->clientId, $this->userId]) as $row) {
			$identity = $this->mailboxSender($row);
			if (!$this->permission->hasActionPermission('contacts', 'contact', 'send')) $identity['problem'] = 'permission';
			elseif ($this->db->fetchOne("SELECT 1 FROM mailbox WHERE clientid = ? AND deleted = 0 AND type = 'shared' AND (LOWER(address) = ? OR LOWER(sendaddress) = ?) LIMIT 1", [$this->clientId, $identity['address'], $identity['address']]))
				$identity['problem'] = 'shared_conflict';
			$list[] = $identity;
		}
		return $list;
	}

	// The sender of a mailbox row (shared or personal) with the problem of its sending account.
	private function mailboxSender(array $row): array
	{
		$identity = ['key' => 'mailbox:' . (int)$row['id'], 'mailboxid' => (int)$row['id'], 'address' => strtolower((string)($row['sendaddress'] ?: $row['address'])),
			'name' => (string)($row['sendername'] ?: $row['name']), 'mailbox' => (string)$row['name'], 'signature' => (string)$row['sendsignature'], 'problem' => null, 'conflict' => null];
		try { self::senderSmtp($this->db, $row); }
		catch (DomainException $exception) { $identity['problem'] = $exception->getMessage(); }
		catch (RuntimeException $exception) { $identity['problem'] = 'sender_password'; }
		return $identity;
	}

	/**
	 * SMTP settings of a shared mailbox's sender (for DEEC_Email::sendMessage()). The tenant account counts only for the
	 * endpoint an administrator approved; the mailbox's own account only with a password bound to its endpoint.
	 * @throws DomainException sender_missing, sender_reapprove, sender_password; RuntimeException when the key is unusable
	 */
	public static function senderSmtp(Zend_Db_Adapter_Abstract $db, array $mailbox): array
	{
		if ($mailbox['sendmode'] === 'client') {
			$config = $db->fetchRow('SELECT id, clientid, smtphost, smtpport, smtpauth, smtpsecure, smtpuser, smtppass, smtpcredential FROM config WHERE clientid = ? ORDER BY id LIMIT 1', [(int)$mailbox['clientid']]);
			if (!$config || DEEC_Mail_Smtp::endpoint('client', $config) === null) throw new DomainException('sender_missing');
			if (empty($mailbox['sendbinding']) || !hash_equals((string)$mailbox['sendbinding'], self::binding(DEEC_Mail_Smtp::endpoint('client', $config)))) throw new DomainException('sender_reapprove');
			$source = 'client';
		} elseif ($mailbox['sendmode'] === 'own') {
			$config = $mailbox;
			$source = 'mailbox';
		} else throw new DomainException('sender_missing');
		if (!DEEC_Filter::isValidEmail((string)($mailbox['sendaddress'] ?: $mailbox['address']))) throw new DomainException('sender_missing');
		try { $smtp = DEEC_Mail_Smtp::config($source, $config); }
		catch (DomainException | InvalidArgumentException $exception) { throw new DomainException('sender_password'); }
		if (!$smtp || !$smtp['auth']) throw new DomainException('sender_password');
		return $smtp;
	}

	/** Approval binding of the tenant account: server, port, transport and account name (never the password). */
	public static function binding(?array $endpoint): string
	{
		if (!$endpoint) return '';
		return hash('sha256', json_encode([DEEC_Mail_NetworkPolicy::host($endpoint['host']) ?? strtolower($endpoint['host']), (int)$endpoint['port'], $endpoint['secure'], $endpoint['user']], JSON_THROW_ON_ERROR));
	}

	/** Every sender this user may write new messages with (usable ones and those with a problem to fix): the profile, further personal senders, shared mailboxes. */
	public function identities(): array
	{
		$list = [$this->personal(), ...$this->senders()];
		foreach ($this->db->fetchCol("SELECT b.id FROM mailbox b JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id WHERE b.clientid = ? AND mu.userid = ? AND mu.cansend = 1 AND b.deleted = 0 AND b.type = 'shared' ORDER BY b.name, b.id",
			[$this->clientId, $this->userId]) as $id) if ($identity = $this->shared((int)$id)) $list[] = $identity;
		return $list;
	}

	/**
	 * Whether a message sent with this sender may carry assignments to the history (Mail_Service_Links rules for its copy):
	 * the profile and own personal mailboxes always; a shared mailbox only for an active member with the edit permission,
	 * since the send permission alone never creates an assignment the colleagues share.
	 */
	public function linkable(?int $mailboxId): bool
	{
		if ($mailboxId === null) return true;
		return (bool)$this->db->fetchOne("SELECT 1 FROM mailbox b LEFT JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id AND mu.userid = ? AND mu.canwork = 1"
			. " JOIN user u ON u.id = ? AND u.clientid = b.clientid AND u.activated = 1 AND u.deleted = 0"
			. " WHERE b.clientid = ? AND b.id = ? AND b.deleted = 0 AND ((b.type = 'personal' AND b.owneruserid = u.id) OR (b.type = 'shared' AND mu.userid IS NOT NULL))",
			[$this->userId, $this->userId, $this->clientId, $mailboxId]);
	}

	/** The newest send of any author answering or forwarding a message: what an editor opened now has seen. */
	public function latest(int $sourceId): int
	{
		return (int)$this->db->fetchOne('SELECT COALESCE(MAX(id), 0) FROM mailsend WHERE clientid = ? AND sourceid = ?', [$this->clientId, $sourceId]);
	}

	/** Message key of a sender problem (personal() and shared() codes). */
	public static function problemKey(string $problem): string { return 'MAIL_SENDER_' . strtoupper((string)preg_replace('/^sender_/', '', $problem)); }

	/** Whether the user can write at all (navigation and the compose pages). */
	public function available(): bool
	{
		foreach ($this->identities() as $identity) if ($identity['problem'] === null) return true;
		return false;
	}

	/**
	 * Senders allowed for a draft: any one for a new message; for a reply or forward only senders of the source message's
	 * mailbox, and only for a reader who may send as it: the shared mailbox; for an own personal mailbox its own sender,
	 * else the profile account with the mailbox's address, else every personal sender (the author chooses one).
	 * @return array list of identities (with problems); empty when the source does not allow writing from it
	 */
	public function allowed(string $kind, ?array $source): array
	{
		if ($kind === 'new') return $this->identities();
		if (!$source) return [];
		if ($source['mailboxtype'] === 'personal') {
			if ((int)$source['owneruserid'] !== $this->userId) return [];
			$personal = [$this->personal(), ...$this->senders()];
			foreach ($personal as $identity) if ($identity['mailboxid'] === (int)$source['mailboxid']) return [$identity];
			$address = strtolower((string)$this->db->fetchOne('SELECT address FROM mailbox WHERE clientid = ? AND id = ?', [$this->clientId, (int)$source['mailboxid']]));
			return $personal[0]['address'] === $address ? [$personal[0]] : $personal;
		}
		$identity = $this->shared((int)$source['mailboxid']);
		return $identity ? [$identity] : [];
	}

	/** A message the user may read (Mail_Model_Inbox rules) with its mailbox owner, for replies and forwards. */
	public function source(int $id): array
	{
		$message = (new Mail_Model_Inbox($this->db))->message($id);
		$message['owneruserid'] = (int)$this->db->fetchOne('SELECT owneruserid FROM mailbox WHERE clientid = ? AND id = ?', [$this->clientId, (int)$message['mailboxid']]);
		return $message;
	}

	/** Own addresses that never get a reply: every sender address of the user and the addresses of the mailbox. */
	private function own(?array $source): array
	{
		$own = [];
		foreach ($this->identities() as $identity) $own[] = $identity['address'];
		$own[] = strtolower((string)$this->db->fetchOne('SELECT email FROM user WHERE id = ? AND clientid = ?', [$this->userId, $this->clientId]));
		if ($source) foreach ($this->db->fetchRow('SELECT address, sendaddress FROM mailbox WHERE clientid = ? AND id = ?', [$this->clientId, (int)$source['mailboxid']]) ?: [] as $value) $own[] = strtolower((string)$value);
		return array_values(array_filter(array_unique($own)));
	}

	/**
	 * Initial content of a new draft (not stored until the author changes something): recipients from the source's
	 * headers only (Reply-To before From; for an own sent message its recipients), the subject with exactly one prefix,
	 * the sender's signature once and the quoted original. Nothing is guessed.
	 */
	public function prefill(string $kind, ?int $sourceId, ?string $identityKey = null): array
	{
		if (!in_array($kind, self::KINDS, true) || ($kind === 'new') !== ($sourceId === null)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$source = $sourceId ? $this->source($sourceId) : null;
		$identities = array_values(array_filter($this->allowed($kind, $source), fn(array $identity) => $identity['problem'] === null));
		if (!$identities) throw new RuntimeException('MAIL_COMPOSE_DENIED', 403);
		// The sender asked for, the only usable one, or for a new message the profile account; otherwise the author
		// chooses (never a shared sender because of its position in the list).
		$identity = count($identities) === 1 ? $identities[0] : null;
		foreach ($identities as $candidate) if ($candidate['key'] === $identityKey || (!$identity && $kind === 'new' && $candidate['key'] === 'user')) $identity = $candidate;
		$values = ['kind' => $kind, 'sourceid' => $sourceId, 'identity' => $identity['key'] ?? '', 'recipients' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => self::signature($identity['signature'] ?? '')];
		if (!$source) return $values;
		$own = $this->own($source);
		$addresses = fn(array $list) => array_values(array_filter(array_map(fn(array $item) => strtolower((string)$item['address']), $list), fn(string $address) => DEEC_Filter::isValidEmail($address)));
		$subject = (string)preg_replace('/^\s*(?:' . self::PREFIXES . ')+/iu', '', (string)$source['subject']);
		$translate = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
		$prefix = fn(string $key, string $fallback) => $translate ? $translate->t($key) : $fallback;
		if ($kind === 'forward') {
			$values['subject'] = $prefix('MAIL_COMPOSE_PREFIX_FORWARD', 'Fwd:') . ' ' . $subject;
		} else {
			$values['subject'] = $prefix('MAIL_COMPOSE_PREFIX_REPLY', 'Re:') . ' ' . $subject;
			$sender = strtolower((string)$source['fromaddress']);
			// An own sent message is answered to its recipients (the partner), never to oneself.
			$to = in_array($sender, $own, true) ? $addresses($source['recipients']) : ($addresses($source['replyto']) ?: (DEEC_Filter::isValidEmail($sender) ? [$sender] : []));
			$cc = $kind === 'replyall' ? array_merge($addresses($source['recipients']), $addresses($source['cc'])) : [];
			$to = array_values(array_unique(array_diff($to, $own)));
			$values['recipients'] = implode(', ', $to);
			$values['cc'] = implode(', ', array_values(array_unique(array_diff($cc, $own, $to))));
		}
		$values['body'] .= self::quote($source, $kind, $translate);
		return $values;
	}

	/**
	 * A reply written in the list (Mail_IndexController::replyAction()) to a received message: exactly what prefill()
	 * gives for a reply (sender, recipients, subject, the quoted original, no attachments), the author's text in front of
	 * the signature. Only with one usable sender, which is never chosen for the author, and without an open reply draft
	 * of the author, which is continued in the editor and never overwritten. bound binds what the list showed: sender,
	 * recipients, subject, the content of the original and the conversation as it was; newcomers are recipients who
	 * appear nowhere in it (From, To, Cc). Nothing is stored here.
	 * @return array{state: string, draft?: array, values?: array, bound?: string, to?: list<string>, newcomers?: list<string>, identity?: array}
	 *   state ready, draft (an open reply draft of the author), editor (only the editor can answer it) or none (no usable sender)
	 */
	public function quick(array $source, array $thread): array
	{
		$draft = $this->db->fetchRow("SELECT id, modified FROM maildraft WHERE clientid = ? AND userid = ? AND sourceid = ? AND kind IN ('reply', 'replyall') AND state = 'open' ORDER BY modified DESC, id DESC LIMIT 1",
			[$this->clientId, $this->userId, (int)$source['id']]);
		if ($draft) return ['state' => 'draft', 'draft' => $draft];
		$identities = array_values(array_filter($this->allowed('reply', $source), fn(array $identity) => $identity['problem'] === null));
		if (!$identities) return ['state' => 'none'];
		if (count($identities) !== 1 || in_array(strtolower((string)$source['fromaddress']), $this->own($source), true)) return ['state' => 'editor'];
		$values = $this->prefill('reply', (int)$source['id'], $identities[0]['key']);
		[$to] = self::addresses($values['recipients']);
		if (!$to || !str_starts_with($values['body'], '<p></p>')) return ['state' => 'editor'];
		$known = [strtolower((string)$source['fromaddress'])];
		foreach (['recipients', 'cc'] as $field) foreach ($source[$field] as $item) $known[] = strtolower((string)$item['address']);
		foreach ($thread as $row) $known[] = strtolower((string)$row['fromaddress']);
		$bound = hash('sha256', json_encode([$this->clientId, $this->userId, (int)$source['id'], (string)$source['rawsha256'], $values['identity'], $values['recipients'], $values['cc'], $values['subject'],
			hash('sha256', $values['body']), array_map('intval', array_column($thread, 'id'))], JSON_THROW_ON_ERROR));
		return ['state' => 'ready', 'values' => $values, 'bound' => $bound, 'to' => $to, 'newcomers' => array_values(array_diff($to, $known)),
			'identity' => ['address' => $identities[0]['address'], 'name' => $identities[0]['name']]];
	}

	/**
	 * The author's plain text of a reply from the list as the first paragraphs of its content: line breaks normalized,
	 * control characters other than tab and line break removed, everything escaped (never markup or headers).
	 */
	public static function replyText(string $text): string
	{
		if (!preg_match('//u', $text)) throw new DomainException('MAIL_COMPOSE_INVALID');
		$text = trim((string)preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', str_replace(["\r\n", "\r"], "\n", $text)));
		if ($text === '') throw new DomainException('MAIL_REPLY_TEXT_EMPTY');
		$html = implode('', array_map(static fn(string $part) => '<p>' . str_replace("\n", '<br>', htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>', preg_split('/\n{2,}/', $text)));
		if (strlen($html) > self::MAX_BODY) throw new DomainException('MAIL_COMPOSE_BODY_TOO_LONG');
		return $html;
	}

	// The signature once, marked so that a change of the sender replaces it instead of adding a second one.
	public static function signature(string $signature): string
	{
		$html = trim(DEEC_Mail_Html::sanitize($signature)['html']);
		return '<p></p><div class="dw-signature">' . ($html !== '' ? '<p>-- </p>' . $html : '') . '</div>';
	}

	/** The original as quoted, sanitized content: never scripts, forms or external images; its text is never evaluated. */
	public static function quote(array $source, string $kind, $translate = null): string
	{
		$t = fn(string $key) => $translate ? $translate->t($key) : $key;
		$e = fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$html = $source['bodyhtml'] !== null ? trim(DEEC_Mail_Html::sanitize((string)$source['bodyhtml'])['html']) : '';
		$content = $html !== '' ? $html : nl2br($e(trim((string)$source['bodytext'])), false);
		$from = trim((string)$source['fromname']) !== '' ? $source['fromname'] . ' <' . $source['fromaddress'] . '>' : (string)$source['fromaddress'];
		$utc = $source['sentutc'] ?? $source['receivedutc'];
		// In the author's language and time zone, as the message list shows it.
		$date = $utc ? (string)(new IntlDateFormatter($translate ? $translate->getLocale() : 'en_US', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, date_default_timezone_get()))
			->format(new DateTimeImmutable($utc, new DateTimeZone('UTC'))) : '';
		if ($kind === 'forward') {
			$list = fn(array $items) => implode(', ', array_map(fn(array $item) => $item['address'], $items));
			$header = '<p>-------- ' . $e($t('MAIL_COMPOSE_FORWARDED')) . ' --------<br>' . $e($t('MAIL_FROM')) . ': ' . $e($from) . '<br>' . $e($t('MAIL_DATE')) . ': ' . $e($date)
				. '<br>' . $e($t('MAIL_SUBJECT')) . ': ' . $e($source['subject']) . '<br>' . $e($t('MAIL_TO')) . ': ' . $e($list($source['recipients']))
				. ($source['cc'] ? '<br>' . $e($t('MAIL_CC')) . ': ' . $e($list($source['cc'])) : '') . '</p>';
			return $header . '<div class="dw-quote">' . $content . '</div>';
		}
		return '<p>' . $e(sprintf($t('MAIL_COMPOSE_WROTE'), $date, $from)) . '</p><blockquote class="dw-quote">' . $content . '</blockquote>';
	}

	/**
	 * Addresses from a recipient field: separated by comma, semicolon or line breaks, optionally as "Name <address>".
	 * International domains are converted to their ASCII form. @return array{0: list<string>, 1: list<string>} valid, invalid
	 */
	public static function addresses(string $value): array
	{
		$valid = $invalid = [];
		foreach (preg_split('/[,;\r\n]+/', $value) as $part) {
			$part = trim($part);
			if ($part === '') continue;
			$address = preg_match('/<([^<>]*)>\s*$/', $part, $match) ? trim($match[1]) : $part;
			$address = (string)DEEC_Filter::email($address);
			$at = strrpos($address, '@');
			if ($at !== false && preg_match('/[^\x00-\x7f]/', substr($address, $at + 1)) && function_exists('idn_to_ascii')) {
				$domain = idn_to_ascii(substr($address, $at + 1), IDNA_DEFAULT | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
				$address = $domain !== false ? substr($address, 0, $at + 1) . $domain : $address;
			}
			if (strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n<>",;]/', $address)) $valid[strtolower($address)] = strtolower($address);
			else $invalid[] = $part;
		}
		return [array_values($valid), $invalid];
	}

	/**
	 * Suppression hints for the addresses in the editor, by field (first field wins): 'marketing' (only marketing refused,
	 * the message is sent), 'blocked' (bounce, complaint or unclear reason: sending is refused) or 'unknown' (not
	 * checkable). Only for the author's screen: never stored and never sent; the binding check runs before the handoff.
	 */
	public function notices(array $input): array
	{
		$fields = [];
		foreach (['recipients', 'cc', 'bcc'] as $field) foreach (self::addresses(is_string($input[$field] ?? null) ? $input[$field] : '')[0] as $address) $fields[$address] ??= $field;
		$protection = new DEEC_Emailsuppression($this->db);
		$notices = [];
		foreach (array_slice($fields, 0, self::MAX_RECIPIENTS, true) as $address => $field) {
			try { $state = $protection->correspondence($this->clientId, (string)$address); } catch (Throwable $exception) { $state = 'unknown'; }
			if ($state !== null) $notices[] = ['field' => $field, 'address' => (string)$address, 'state' => $state];
		}
		return $notices;
	}

	/** Own drafts in a state (open: still editable), newest first, one page of DRAFTS_PAGE. */
	public function drafts(string $state = 'open', int $page = 1): array
	{
		return $this->db->fetchAll('SELECT d.id, d.kind, d.subject, d.recipients, d.modified, d.state, d.mailboxid, b.name AS mailbox, ' . self::readableSql() . ' AS readable'
			. ' FROM maildraft d LEFT JOIN mailbox b ON b.clientid = d.clientid AND b.id = d.mailboxid'
			. ' WHERE d.clientid = ? AND d.userid = ? AND d.state = ? ORDER BY d.modified DESC, d.id DESC LIMIT ' . self::DRAFTS_PAGE . ' OFFSET ' . (max(1, $page) - 1) * self::DRAFTS_PAGE,
			[$this->clientId, $this->userId, $state]);
	}

	public function draftCount(string $state = 'open'): int
	{
		return (int)$this->db->fetchOne('SELECT COUNT(*) FROM maildraft WHERE clientid = ? AND userid = ? AND state = ?', [$this->clientId, $this->userId, $state]);
	}

	// Whether the author may still read the source message of a draft (none: a new message), as the inbox shows it.
	private static function readableSql(): string
	{
		return '(d.sourceid IS NULL OR EXISTS (SELECT 1 FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid AND b.deleted = 0'
			. ' JOIN mailboxuser mu ON mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid AND mu.userid = d.userid WHERE m.clientid = d.clientid AND m.id = d.sourceid AND '
			. Mail_Service_Links::visible() . '))';
	}

	/** Whether the source message of an own draft is still readable for its author (a new message has none). */
	public function readable(int $id): bool
	{
		return (bool)(int)$this->db->fetchOne('SELECT ' . self::readableSql() . ' FROM maildraft d WHERE d.clientid = ? AND d.id = ? AND d.userid = ?', [$this->clientId, $id, $this->userId]);
	}

	/** Whether a text says that something is attached ("anbei", "im Anhang", "attached", …), for a reply without attachments. */
	public static function mentionsAttachment(string $text): bool
	{
		return (bool)preg_match('/' . self::ATTACHED . '/iu', $text);
	}

	/**
	 * The author's own text of a draft whose original may no longer be read: what precedes the signature (kept), or without
	 * a signature what precedes the quoted original and the line introducing it. The quote, its header and everything after
	 * them are left out, also text written into or below the quote.
	 */
	public static function ownText(string $body): string
	{
		$document = new DOMDocument();
		$document->loadHTML('<?xml encoding="UTF-8"><body>' . $body . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		$xpath = new DOMXPath($document);
		$has = fn(DOMNode $node, string $class) => $node instanceof DOMElement && $xpath->query('descendant-or-self::*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]', $node)->length > 0;
		$kept = [];
		foreach (iterator_to_array($document->getElementsByTagName('body')->item(0)->childNodes) as $node) {
			if ($has($node, 'dw-quote')) {
				// The line introducing the quote (date and sender of the original) is part of it.
				while ($kept && !end($kept) instanceof DOMElement) array_pop($kept);
				if ($kept && end($kept)->nodeName === 'p') array_pop($kept);
				break;
			}
			$kept[] = $node;
			if ($has($node, 'dw-signature')) break;
		}
		return implode('', array_map(fn(DOMNode $node) => $document->saveHTML($node), $kept));
	}

	/**
	 * Continues a draft whose original the author may no longer read as a new message: only the author's own text (ownText())
	 * and own uploaded files remain; recipients, subject, quote and the original's files are removed.
	 */
	public function adopt(int $id, int $revision): array
	{
		$draft = $this->draft($id);
		if ($draft['sourceid'] === null || $this->readable($id)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->db->beginTransaction();
		try {
			$this->revise($id, $revision, ['kind' => 'new', 'sourceid' => null, 'sourceseen' => 0, 'recipients' => '', 'cc' => '', 'bcc' => '', 'subject' => '', 'body' => self::ownText((string)$draft['body'])]);
			$this->db->delete('maildraftfile', ['clientid = ?' => $this->clientId, 'draftid = ?' => $id, 'mailattachmentid IS NOT NULL']);
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		return ['id' => $id, 'revision' => $revision + 1];
	}

	/** One own draft with its attachments; drafts of other authors do not exist for this user (404). */
	public function draft(int $id, bool $lock = false): array
	{
		$draft = $this->db->fetchRow('SELECT * FROM maildraft WHERE clientid = ? AND id = ? AND userid = ?' . ($lock ? ' FOR UPDATE' : ''), [$this->clientId, $id, $this->userId]);
		if (!$draft) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$draft['files'] = $this->db->fetchAll('SELECT id, mailattachmentid, knowledgefileid, knowledgerevision, filename, contenttype, size, sha256, path FROM maildraftfile WHERE clientid = ? AND draftid = ? ORDER BY id', [$this->clientId, $id]);
		return $draft;
	}

	/** The identity of a draft (key) as stored. */
	public static function identityKey(array $draft): string { return $draft['mailboxid'] !== null ? 'mailbox:' . (int)$draft['mailboxid'] : 'user'; }

	/** A new key for one message begun in the editor (the form's hidden field `token`). */
	public static function token(): string { return bin2hex(random_bytes(16)); }

	/** Whether the message of this editor token was closed already (sent or discarded): a repeated request is answered with it. */
	public function closed(string $token): bool
	{
		return (bool)$this->db->fetchOne("SELECT 1 FROM maildraft WHERE clientid = ? AND userid = ? AND token = ? AND state <> 'open'", [$this->clientId, $this->userId, $token]);
	}

	/**
	 * The draft of a message begun in one editor (its token) for a request that does not know the draft's id yet: the
	 * first request creates it (unique per tenant, author and token: parallel requests find the one created), later ones
	 * continue it with their state (the latest input counts, as for the id). When that draft is closed (sent or
	 * discarded) the same state is answered with it ('closed': its known attempt); a different state, or input of
	 * another message, is stored as a new draft without the token ('copy'), never sent under the earlier release. A save
	 * of the editor's script ($copy false) stores no copy: an autosave arriving after the message was sent or discarded
	 * never brings it back (410).
	 * @return array{id: int, revision: int, state: ?string} state null, 'closed' or 'copy'
	 */
	public function claim(string $token, array $input, bool $copy = true): array
	{
		if (!preg_match(self::TOKEN, $token)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$find = fn() => $this->db->fetchRow('SELECT id FROM maildraft WHERE clientid = ? AND userid = ? AND token = ?', [$this->clientId, $this->userId, $token]);
		$found = $find();
		if (!$found) {
			try { return $this->save(0, 0, $input, $token) + ['state' => null]; }
			catch (Zend_Db_Statement_Exception $exception) {
				// A parallel request of the same editor created it first (it is committed when the unique key reports it).
				$previous = $exception->getPrevious();
				if (!$previous instanceof PDOException || (int)($previous->errorInfo[1] ?? 0) !== 1062 || !($found = $find())) throw $exception;
			}
		}
		$draft = $this->draft((int)$found['id']);
		$sourceId = isset($input['sourceid']) && (int)$input['sourceid'] > 0 ? (int)$input['sourceid'] : null;
		$same = ($input['kind'] ?? null) === $draft['kind'] && $sourceId === ($draft['sourceid'] !== null ? (int)$draft['sourceid'] : null);
		if ($same && $draft['state'] === 'open') {
			try { return ['id' => (int)$draft['id'], 'revision' => $this->current((int)$draft['id'], (int)$draft['revision'], $input), 'state' => null]; }
			catch (RuntimeException $exception) {
				// Sent or discarded by a parallel request since it was read: answered as the closed draft it is now.
				if ($exception->getCode() !== 410) throw $exception;
				$draft = $this->draft((int)$draft['id']);
			}
		}
		if ($same && $this->unchanged($draft, $input)) return ['id' => (int)$draft['id'], 'revision' => (int)$draft['revision'], 'state' => 'closed'];
		if (!$copy) throw $draft['state'] === 'open' ? new RuntimeException('MAIL_DRAFT_CONFLICT', 409) : new RuntimeException('MAIL_DRAFT_CLOSED', 410);
		return $this->save(0, 0, $input) + ['state' => 'copy'];
	}

	/**
	 * Stores the author's input as the next revision of a draft; a new draft is created with its first change. Only the
	 * revision the author's page knows can be replaced: a late response or a second window never overwrites a newer
	 * state (409). The state stored already is not written again: a request repeated after a lost answer, or a window
	 * showing that state, learns the revision holding it. Sent and discarded drafts are never changed again (410).
	 * @return array{id: int, revision: int}
	 */
	public function save(int $id, int $revision, array $input, ?string $token = null): array
	{
		$values = $this->values($input);
		$now = gmdate('Y-m-d H:i:s');
		if ($id === 0) {
			$kind = (string)($input['kind'] ?? '');
			$sourceId = isset($input['sourceid']) && (int)$input['sourceid'] > 0 ? (int)$input['sourceid'] : null;
			if (!in_array($kind, self::KINDS, true) || ($kind === 'new') !== ($sourceId === null)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$source = $sourceId ? $this->source($sourceId) : null;
			$identity = $this->identity($kind, $source, (string)($input['identity'] ?? ''));
			// What the editor had seen when it opened (never more than exists now), so an answer sent before this first save counts as new.
			$latest = $sourceId ? $this->latest($sourceId) : 0;
			if ($sourceId && isset($input['seen']) && is_scalar($input['seen']) && preg_match('/^\d{1,19}$/D', (string)$input['seen'])) $latest = min($latest, (int)$input['seen']);
			// Within the caller's transaction when there is one (a suggestion taken together with its record, Mail_Service_Suggest).
			$own = !$this->db->getConnection()->inTransaction();
			if ($own) $this->db->beginTransaction();
			try {
				$this->db->insert('maildraft', ['clientid' => $this->clientId, 'userid' => $this->userId, 'mailboxid' => $identity['mailboxid'], 'kind' => $kind, 'sourceid' => $sourceId, 'sourceseen' => $latest, 'token' => $token,
					'state' => 'open', 'revision' => 1, 'created' => $now, 'modified' => $now] + $values);
				$id = (int)$this->db->lastInsertId();
				// A forward carries the original's attachments whose bytes can be proven identical; the author may remove them.
				if ($kind === 'forward') foreach ($this->forwardable($source) as $part) $this->db->insert('maildraftfile', ['clientid' => $this->clientId, 'draftid' => $id, 'mailattachmentid' => (int)$part['id'],
					'filename' => $part['filename'], 'contenttype' => $part['contenttype'], 'size' => (int)$part['size'], 'sha256' => $part['sha256'], 'created' => $now]);
				if ($own) $this->db->commit();
			} catch (Throwable $exception) { if ($own) $this->db->rollBack(); throw $exception; }
			return ['id' => $id, 'revision' => 1];
		}
		$draft = $this->draft($id);
		if ($draft['state'] === 'open' && $this->unchanged($draft, $input)) return ['id' => $id, 'revision' => (int)$draft['revision']];
		$identity = $this->identity((string)$draft['kind'], $draft['sourceid'] !== null ? $this->source((int)$draft['sourceid']) : null, (string)($input['identity'] ?? self::identityKey($draft)));
		$this->revise($id, $revision, ['mailboxid' => $identity['mailboxid']] + $values);
		return ['id' => $id, 'revision' => $revision + 1];
	}

	/**
	 * The revision that holds exactly the given input: the stored one when nothing differs (also after a lost answer),
	 * otherwise the next one stored on top of $revision. Sending a form without scripts this way sends what the author
	 * sees, never an older or newer state.
	 */
	public function current(int $id, int $revision, array $input): int
	{
		if ($this->draft($id)['state'] !== 'open') throw new RuntimeException('MAIL_DRAFT_CLOSED', 410);
		return $this->save($id, $revision, $input)['revision'];
	}

	// Whether the input holds exactly the stored state of the draft (sender, recipients, subject, text, assignments).
	private function unchanged(array $draft, array $input): bool
	{
		$same = (string)($input['identity'] ?? self::identityKey($draft)) === self::identityKey($draft);
		foreach ($this->values($input) as $column => $value) $same = $same && (string)$draft[$column] === (string)$value;
		return $same;
	}

	/**
	 * Puts text above the content of an open own draft as its next revision (a reply suggestion, Mail_Service_Suggest):
	 * nothing of the draft is removed; an editor still open on the previous revision learns of the change (409).
	 * @return array{id: int, revision: int}
	 */
	public function prepend(int $id, int $revision, string $html): array
	{
		$body = $html . $this->draft($id)['body'];
		if (strlen($body) > self::MAX_BODY) throw new DomainException('MAIL_COMPOSE_BODY_TOO_LONG');
		$this->revise($id, $revision, ['body' => $body]);
		return ['id' => $id, 'revision' => $revision + 1];
	}

	/**
	 * Replaces $old at the very beginning of the body of an open draft by $html, only on the revision the author saw and
	 * only while the body still begins with exactly $old (as it was put in); the rest of the body and the attachments stay.
	 * @return ?array{id: int, revision: int} null when the body no longer begins with $old
	 * @throws RuntimeException 409/410 as revise(); DomainException MAIL_COMPOSE_BODY_TOO_LONG
	 */
	public function replace(int $id, int $revision, string $old, string $html): ?array
	{
		$draft = $this->draft($id, true);
		if ($old === '' || (int)$draft['revision'] !== $revision || !str_starts_with((string)$draft['body'], $old)) return null;
		$body = $html . substr((string)$draft['body'], strlen($old));
		if (strlen($body) > self::MAX_BODY) throw new DomainException('MAIL_COMPOSE_BODY_TOO_LONG');
		$this->revise($id, $revision, ['body' => $body]);
		return ['id' => $id, 'revision' => $revision + 1];
	}

	/** Whether input for a new message holds nothing of the author's own (only the sender's signature): it is not stored. */
	public static function blank(array $input): bool
	{
		foreach (['recipients', 'cc', 'bcc', 'subject'] as $name) if (trim(is_string($input[$name] ?? null) ? $input[$name] : '') !== '') return false;
		$body = (string)preg_replace('~<div class="dw-signature">.*</div>~is', '', is_string($input['body'] ?? null) ? $input['body'] : '');
		return trim(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{a0}") === '' && empty($input['targets']);
	}

	// The next revision of an open draft, only from the revision the author saw. @throws 410 (sent or discarded), 409 (changed)
	private function revise(int $id, int $revision, array $values): void
	{
		$changed = $this->db->query('UPDATE maildraft SET ' . implode(', ', array_map(fn(string $column) => $column . ' = ?', array_keys($values))) . ($values ? ', ' : '')
			. 'revision = revision + 1, modified = ? WHERE clientid = ? AND id = ? AND userid = ? AND state = \'open\' AND revision = ?',
			[...array_values($values), gmdate('Y-m-d H:i:s'), $this->clientId, $id, $this->userId, $revision])->rowCount();
		if ($changed === 1) return;
		$state = $this->draft($id)['state'];
		throw $state === 'open' ? new RuntimeException('MAIL_DRAFT_CONFLICT', 409) : new RuntimeException('MAIL_DRAFT_CLOSED', 410);
	}

	// The sender of a draft: one of the allowed and usable ones (repeated with every change). @throws 422 none chosen, 403
	private function identity(string $kind, ?array $source, string $key): array
	{
		$allowed = $this->allowed($kind, $source);
		foreach ($allowed as $identity) if ($identity['key'] === $key && $identity['problem'] === null) return $identity;
		if ($key === '' && array_filter($allowed, fn(array $identity) => $identity['problem'] === null)) throw new DomainException('MAIL_COMPOSE_SENDER_CHOOSE');
		throw new RuntimeException('MAIL_COMPOSE_DENIED', 403);
	}

	// Stored fields of a draft from the input; recipient fields keep the text as typed (checked when sending).
	private function values(array $input): array
	{
		$text = fn(string $name, int $limit) => mb_substr(str_replace("\0", '', is_string($input[$name] ?? null) ? $input[$name] : ''), 0, $limit, 'UTF-8');
		$body = is_string($input['body'] ?? null) ? $input['body'] : '';
		if (strlen($body) > self::MAX_BODY) throw new DomainException('MAIL_COMPOSE_BODY_TOO_LONG');
		if (!preg_match('//u', $body)) throw new DomainException('MAIL_COMPOSE_INVALID');
		$targets = array_slice(Mail_Service_Links::keys((array)($input['targets'] ?? [])), 0, 20);
		return ['recipients' => $text('recipients', 30000), 'cc' => $text('cc', 30000), 'bcc' => $text('bcc', 30000), 'subject' => $text('subject', self::MAX_SUBJECT + 100),
			'body' => $body, 'targets' => $targets ? implode(',', array_map(fn(array $key) => $key[0] . ':' . $key[1], $targets)) : null];
	}

	/** Attachments of a source message that can be forwarded: only parts whose original bytes are verified. */
	public function forwardable(?array $source): array
	{
		if (!$source || !$source['attachments']) return [];
		$unverified = (new Mail_Model_Inbox($this->db))->unverifiedAttachments($source);
		$parts = [];
		foreach ($this->db->fetchAll('SELECT id, ordering, filename, contenttype, size, sha256 FROM mailattachment WHERE clientid = ? AND mailmessageid = ? ORDER BY ordering', [$this->clientId, (int)$source['id']]) as $part) {
			if (!in_array((int)$part['ordering'], $unverified, true) && DEEC_Emailattachment::validFilename((string)$part['filename'])) $parts[] = $part;
		}
		return $parts;
	}

	/**
	 * Adds an uploaded file (DEEC_Emailattachment::validUpload()) to the draft as its next revision. The same file under the
	 * same name again (a request repeated after a lost answer) is attached once.
	 */
	public function upload(int $id, int $revision, string $filename, string $temporary): array
	{
		$draft = $this->draft($id);
		if ($draft['state'] !== 'open') throw new RuntimeException('MAIL_DRAFT_CLOSED', 410);
		if (!is_uploaded_file($temporary) && PHP_SAPI !== 'cli') throw new DomainException('MAIL_COMPOSE_UPLOAD_INVALID');
		if (!DEEC_Emailattachment::validUpload($filename, $temporary)) throw new DomainException('MAIL_COMPOSE_UPLOAD_INVALID');
		$content = (string)file_get_contents($temporary);
		$sha256 = hash('sha256', $content);
		foreach ($draft['files'] as $file) if ($file['path'] !== null && $file['filename'] === $filename && hash_equals((string)$file['sha256'], $sha256)) return ['id' => $id, 'revision' => (int)$draft['revision']];
		if (count($draft['files']) >= self::MAX_FILES || array_sum(array_column($draft['files'], 'size')) + strlen($content) > self::MAX_ATTACHMENTS) throw new DomainException('MAIL_COMPOSE_ATTACHMENTS_TOO_LARGE');
		$path = Mail_Model_Database::draftPath($this->clientId, $id, $sha256);
		Mail_Model_Database::store($path, $content, $sha256);
		$this->db->beginTransaction();
		try {
			$this->revise($id, $revision, []);
			$this->db->insert('maildraftfile', ['clientid' => $this->clientId, 'draftid' => $id, 'filename' => $filename, 'contenttype' => (new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream',
				'size' => strlen($content), 'sha256' => $sha256, 'path' => $path, 'created' => gmdate('Y-m-d H:i:s')]);
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		return ['id' => $id, 'revision' => $revision + 1];
	}

	/**
	 * Attaches versions of the tenant's documents to the draft as its next revision, all or none: each one checked as
	 * sendable for the author now (Application_Service_Documents::sendable(), content included) and bound to the
	 * version and the revision of its decisions; the file stays in the central store (no copy, path NULL). A version
	 * attached already is not attached twice (double click, repeated request); a name taken in the draft gets the
	 * document's details. The draft's limits hold for all attachments together.
	 * @throws DomainException MAIL_COMPOSE_DOCUMENTS_NONE, MAIL_COMPOSE_DOCUMENT_<STATE>, MAIL_COMPOSE_ATTACHMENTS_TOO_LARGE
	 */
	public function attachDocuments(int $id, int $revision, array $fileIds, Application_Service_Documents $documents): array
	{
		$draft = $this->draft($id);
		if ($draft['state'] !== 'open') throw new RuntimeException('MAIL_DRAFT_CLOSED', 410);
		$fileIds = array_values(array_unique(array_filter(array_map('intval', array_filter($fileIds, 'is_scalar')), static fn(int $fileId) => $fileId > 0)));
		if (!$fileIds) throw new DomainException('MAIL_COMPOSE_DOCUMENTS_NONE');
		$attached = array_map('intval', array_filter(array_column($draft['files'], 'knowledgefileid')));
		$names = array_map(static fn(string $name) => mb_strtolower($name, 'UTF-8'), array_column($draft['files'], 'filename'));
		$rows = [];
		foreach (array_diff($fileIds, $attached) as $fileId) {
			$checked = $documents->sendable($fileId, null, true);
			if ($checked['state'] !== 'ok') throw new DomainException('MAIL_COMPOSE_DOCUMENT_' . strtoupper($checked['state']));
			$name = $this->documentName($checked['version'], $documents, $names);
			$names[] = mb_strtolower($name, 'UTF-8');
			$rows[] = ['knowledgefileid' => $fileId, 'knowledgerevision' => (int)$checked['version']['revision'], 'filename' => $name, 'contenttype' => (string)$checked['version']['contenttype'],
				'size' => strlen($checked['content']), 'sha256' => hash('sha256', $checked['content'])];
		}
		if (!$rows) return ['id' => $id, 'revision' => (int)$draft['revision']];
		if (count($draft['files']) + count($rows) > self::MAX_FILES || array_sum(array_column($draft['files'], 'size')) + array_sum(array_column($rows, 'size')) > self::MAX_ATTACHMENTS) throw new DomainException('MAIL_COMPOSE_ATTACHMENTS_TOO_LARGE');
		$now = gmdate('Y-m-d H:i:s');
		// Within the caller's transaction when there is one (documents taken with a reply suggestion, Mail_Service_Suggest).
		$own = !$this->db->getConnection()->inTransaction();
		if ($own) $this->db->beginTransaction();
		try {
			$this->revise($id, $revision, []);
			foreach ($rows as $row) $this->db->insert('maildraftfile', ['clientid' => $this->clientId, 'draftid' => $id, 'created' => $now] + $row);
			if ($own) $this->db->commit();
		} catch (Throwable $exception) { if ($own) $this->db->rollBack(); throw $exception; }
		return ['id' => $id, 'revision' => $revision + 1];
	}

	/**
	 * Brings an attached document up to date by the author's deliberate choice, never on its own: a version whose
	 * decisions changed since it was attached is bound to their current revision once it is still sendable, a version
	 * replaced by a newer one is replaced by it. Anything else is refused with its reason (the author removes it).
	 * @throws DomainException MAIL_COMPOSE_DOCUMENT_<STATE>
	 */
	public function renewDocument(int $id, int $revision, int $draftFileId, Application_Service_Documents $documents): array
	{
		$draft = $this->draft($id);
		if ($draft['state'] !== 'open') throw new RuntimeException('MAIL_DRAFT_CLOSED', 410);
		$file = null;
		foreach ($draft['files'] as $row) if ((int)$row['id'] === $draftFileId && $row['knowledgefileid'] !== null) $file = $row;
		if (!$file) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$checked = $documents->sendable((int)$file['knowledgefileid'], null, true);
		if ($checked['state'] === 'superseded') $checked = $documents->sendable((int)$checked['replacement'], null, true);
		if ($checked['state'] !== 'ok') throw new DomainException('MAIL_COMPOSE_DOCUMENT_' . strtoupper($checked['state']));
		$others = array_filter($draft['files'], static fn(array $row) => (int)$row['id'] !== $draftFileId);
		if (in_array((int)$checked['version']['id'], array_map('intval', array_column($others, 'knowledgefileid')), true)) throw new DomainException('MAIL_COMPOSE_DOCUMENT_TWICE');
		if (array_sum(array_column($others, 'size')) + strlen($checked['content']) > self::MAX_ATTACHMENTS) throw new DomainException('MAIL_COMPOSE_ATTACHMENTS_TOO_LARGE');
		$same = (int)$checked['version']['id'] === (int)$file['knowledgefileid'];
		$names = array_map(static fn(string $name) => mb_strtolower($name, 'UTF-8'), array_column($others, 'filename'));
		$this->db->beginTransaction();
		try {
			$this->revise($id, $revision, []);
			$this->db->update('maildraftfile', ['knowledgefileid' => (int)$checked['version']['id'], 'knowledgerevision' => (int)$checked['version']['revision'],
				'filename' => $same ? $file['filename'] : $this->documentName($checked['version'], $documents, $names), 'contenttype' => (string)$checked['version']['contenttype'],
				'size' => strlen($checked['content']), 'sha256' => hash('sha256', $checked['content'])], ['clientid = ?' => $this->clientId, 'id = ?' => $draftFileId]);
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		return ['id' => $id, 'revision' => $revision + 1];
	}

	// The file name of an attached version; a name the draft has already (in any case) gets the document's details, then a number.
	private function documentName(array $version, Application_Service_Documents $documents, array $taken): string
	{
		$name = (string)$version['filename'];
		if (!in_array(mb_strtolower($name, 'UTF-8'), $taken, true)) return $name;
		$entry = $documents->entry((int)$version['knowledgeid']);
		$base = pathinfo($name, PATHINFO_FILENAME);
		$extension = pathinfo($name, PATHINFO_EXTENSION);
		$details = trim(implode(' ', array_filter([$entry['manufacturer'] ?? '', $entry['model'] ?? ''])));
		$details = trim((string)preg_replace('#[,/\\\\\s\p{Cc}]+#u', ' ', $details));
		for ($number = 1; $number < 100; $number++) {
			$label = $number === 1 && $details !== '' ? $details : ($details !== '' ? $details . ' ' . $number : (string)$number);
			$candidate = mb_substr($base . ' (' . $label . ')', 0, 240, 'UTF-8') . ($extension !== '' ? '.' . $extension : '');
			if (!in_array(mb_strtolower($candidate, 'UTF-8'), $taken, true)) return $candidate;
		}
		throw new DomainException('MAIL_COMPOSE_DOCUMENT_TWICE');
	}

	/** Removes an attachment from the draft as its next revision; an uploaded file is deleted once no other entry needs it. */
	public function removeFile(int $id, int $revision, int $fileId): array
	{
		$file = $this->db->fetchRow('SELECT f.id, f.path FROM maildraftfile f JOIN maildraft d ON d.clientid = f.clientid AND d.id = f.draftid WHERE f.clientid = ? AND f.draftid = ? AND f.id = ? AND d.userid = ?',
			[$this->clientId, $id, $fileId, $this->userId]);
		if (!$file) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->db->beginTransaction();
		try {
			$this->revise($id, $revision, []);
			$this->db->delete('maildraftfile', ['clientid = ?' => $this->clientId, 'id = ?' => $fileId]);
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		$this->cleanup($id, $file['path'] !== null ? [$file['path']] : []);
		return ['id' => $id, 'revision' => $revision + 1];
	}

	/** Discards an open draft of the author; it never comes back. */
	public function discard(int $id, int $revision): void
	{
		$this->db->beginTransaction();
		try {
			$this->revise($id, $revision, ['state' => 'discarded']);
			$paths = $this->db->fetchCol('SELECT path FROM maildraftfile WHERE clientid = ? AND draftid = ? AND path IS NOT NULL', [$this->clientId, $id]);
			$this->db->delete('maildraftfile', ['clientid = ?' => $this->clientId, 'draftid = ?' => $id]);
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		$this->cleanup($id, $paths);
	}

	// Deletes uploaded files of a draft that no attachment entry of it references any more (only own draft files).
	public function cleanup(int $id, array $paths): void
	{
		foreach (array_unique($paths) as $path) {
			if ($this->db->fetchOne('SELECT 1 FROM maildraftfile WHERE clientid = ? AND draftid = ? AND path = ? LIMIT 1', [$this->clientId, $id, $path])) continue;
			try { Mail_Model_Database::remove((string)$path); }
			catch (Throwable $exception) { error_log('Mail draft file cleanup failed: ' . get_class($exception)); }
		}
	}

	/**
	 * Recipient suggestions from contacts the user may see (the contacts module's view permission and tenant sharing):
	 * at most 10, by name, number or address. Nothing is suggested without the permission.
	 */
	public function contacts(string $query): array
	{
		$query = mb_substr(trim($query), 0, 100, 'UTF-8');
		if (mb_strlen($query, 'UTF-8') < 2 || !$this->permission->hasPermission('contacts', 'contact', 'view')) return [];
		$owner = (new Mail_Service_Links($this->db))->owner('contact');
		$like = '%' . addcslashes($query, '%_\\') . '%';
		return $this->db->fetchAll("SELECT e.email AS address, c.name1 AS name, c.contactid AS number FROM email e JOIN contact c ON c.id = e.parentid AND c.clientid = e.clientid AND c.deleted = 0"
			. " WHERE e.clientid = ? AND e.module = 'contacts' AND e.controller = 'contact' AND e.deleted = 0 AND e.email <> '' AND (e.email LIKE ? OR c.name1 LIKE ? OR c.name2 LIKE ? OR c.contactid LIKE ?)"
			. ' ORDER BY c.name1, e.ordering, e.id LIMIT 10', [$owner, $like, $like, $like, $like]);
	}
}
