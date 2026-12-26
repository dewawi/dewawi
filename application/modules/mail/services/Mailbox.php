<?php

// Mailbox setup and administration in the selected (home) tenant.
// Personal mailboxes: created and changed only by their owner with the mail/mailbox permission; the owner is the
// only member. Shared mailboxes: managed by tenant administrators; members are assigned explicitly.
// Administrator status alone never grants reading messages; reading always requires membership.
class Mail_Service_Mailbox
{
	public const TEST_BUDGET = 20;
	public const TEST_LIMIT = 5;
	public const TEST_WINDOW = 600;
	private const COLUMNS = ['id', 'clientid', 'name', 'address', 'type', 'owneruserid', 'imaphost', 'imapport', 'imapsecurity', 'imapuser', 'credentialsource', 'credential', 'credentialkey',
		'authfingerprint', 'authorizedby', 'authorized', 'verified', 'syncenabled', 'syncrequested', 'syncblocked', 'syncstatus', 'lastattempt', 'lastsuccess', 'nextattempt', 'failures', 'deleted', 'aimode'];

	private Zend_Db_Adapter_Abstract $db;
	private int $clientId;
	private int $userId;
	private bool $admin;
	private DEEC_Permission $permission;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$context = DEEC_Mail_Access::context();
		if (!$context) throw new RuntimeException('MAIL_DENIED', 403);
		[$this->clientId, $this->userId] = $context;
		$user = (array)Zend_Registry::get('User');
		// Administration and setup only in the account's own tenant, never through tenant switching (context()).
		$this->admin = !empty($user['admin']);
		$this->permission = new DEEC_Permission($user);
		$this->db = $db ?? Mail_Model_Database::adapter();
	}

	public function admin(): bool { return $this->admin; }
	public function userId(): int { return $this->userId; }
	public function canCreatePersonal(): bool { return $this->permission->hasPermission('mail', 'mailbox', 'add'); }
	private function canEditPersonal(): bool { return $this->permission->hasPermission('mail', 'mailbox', 'edit'); }

	/** Whether the management page is available at all: setup permission, administration or a membership. */
	public function available(): bool
	{
		return $this->admin || $this->canCreatePersonal() || (bool)$this->db->fetchOne('SELECT 1 FROM mailboxuser mu JOIN mailbox b ON b.clientid = mu.clientid AND b.id = mu.mailboxid AND b.deleted = 0 WHERE mu.clientid = ? AND mu.userid = ? LIMIT 1', [$this->clientId, $this->userId]);
	}

	/** Mailboxes this user may see on the management page, each with its role. */
	public function overview(): array
	{
		$rows = $this->db->fetchAll('SELECT b.*, u.name AS ownername, f.servercount, f.pendingcount, f.skippedcount, f.ambiguouscount, (mu.userid IS NOT NULL) AS member FROM mailbox b'
			. ' LEFT JOIN user u ON u.id = b.owneruserid AND u.clientid = b.clientid LEFT JOIN mailfolder f ON f.clientid = b.clientid AND f.mailboxid = b.id AND f.name = ?'
			. ' LEFT JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id AND mu.userid = ? WHERE b.clientid = ? AND b.deleted = 0 ORDER BY b.type DESC, b.name, b.id',
			[Mail_Service_Sync::FOLDER, $this->userId, $this->clientId]);
		$visible = [];
		foreach ($rows as $row) if (($role = $this->role($row)) !== null) $visible[] = ['role' => $role, 'status' => self::status($row)] + $this->safe($row);
		return $visible;
	}

	/** owner, admin (manages shared, may pause personal), member or null. */
	private function role(array $row): ?string
	{
		if ($row['type'] === 'personal' && (int)$row['owneruserid'] === $this->userId) return 'owner';
		if ($this->admin) return 'admin';
		return !empty($row['member']) ? 'member' : null;
	}

	// Never hand stored secrets or fingerprints to views.
	private function safe(array $row): array
	{
		$row['credentialstored'] = (string)($row['credential'] ?? '') !== '';
		unset($row['credential'], $row['credentialkey'], $row['authfingerprint'], $row['smtpcredential'], $row['sendbinding']);
		return $row;
	}

	/** @return array the mailbox with role and status; missing and foreign mailboxes are indistinguishable (404) */
	public function find(int $id): array
	{
		// Read state changes still to be written to the server or refused by it (personal mailboxes only have them).
		$open = static fn(string $state) => '(SELECT COUNT(*) FROM mailmessageuser r JOIN mailmessage m ON m.clientid = r.clientid AND m.id = r.mailmessageid WHERE r.clientid = b.clientid'
			. ' AND r.serverstate = \'' . $state . '\' AND m.mailboxid = b.id)';
		$row = $this->db->fetchRow('SELECT b.*, u.name AS ownername, f.servercount, f.pendingcount, f.skippedcount, f.ambiguouscount, f.lastsync, (mu.userid IS NOT NULL) AS member,'
			. ' ' . $open('pending') . ' AS readpending, ' . $open('rejected') . ' AS readrefused, ' . Mail_Service_Ai::released() . ' AS aireleased FROM mailbox b'
			. ' LEFT JOIN user u ON u.id = b.owneruserid AND u.clientid = b.clientid LEFT JOIN mailfolder f ON f.clientid = b.clientid AND f.mailboxid = b.id AND f.name = ?'
			. ' LEFT JOIN mailboxuser mu ON mu.clientid = b.clientid AND mu.mailboxid = b.id AND mu.userid = ? WHERE b.clientid = ? AND b.id = ? AND b.deleted = 0',
			[Mail_Service_Sync::FOLDER, $this->userId, $this->clientId, $id]);
		$role = $row ? $this->role($row) : null;
		if (!$role) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		// The mode of a personal mailbox counts only with its owner's release, and only its owner sees it.
		if ($row['type'] === 'personal' && (!(int)$row['aireleased'] || $role !== 'owner')) [$row['aimode'], $row['autosuggest']] = ['off', 0];
		return ['role' => $role, 'status' => self::status($row), 'manage' => $this->manages($row), 'reuse' => $this->manages($row) && Mail_Service_Account::reusable(
			($source = $this->reuseSource($row)) ? Mail_Service_Account::smtp($this->db, $row, $source) : null, (string)$row['imaphost'], (int)$row['imapport'], (string)$row['imapsecurity'], (string)$row['imapuser'])] + $this->safe($row);
	}

	// Raw row for changes after the role check.
	private function row(int $id): array
	{
		$row = $this->db->fetchRow('SELECT ' . implode(', ', self::COLUMNS) . ' FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0', [$this->clientId, $id]);
		if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $row;
	}

	/** Display state: paused, waiting, ok, importing, retrying or a problem code that needs action. */
	public static function status(array $row): string
	{
		if (empty($row['imaphost'])) return !empty($row['sendmode']) ? 'sendonly' : 'local';
		if (!(int)$row['syncenabled']) return 'paused';
		if ((int)$row['syncblocked']) return (string)$row['syncstatus'];
		if (in_array($row['syncstatus'], ['ok', 'importing'], true)) return $row['syncstatus'];
		return $row['syncstatus'] === null ? 'waiting' : 'retrying';
	}

	/** May the current user change the settings of this mailbox? */
	public function manages(array $row): bool
	{
		return $row['type'] === 'personal' ? (int)$row['owneruserid'] === $this->userId && $this->canEditPersonal() : $this->admin;
	}

	private function managed(int $id): array
	{
		$row = $this->row($id);
		if (!$this->manages($row)) throw new RuntimeException('MAIL_DENIED', 403);
		return $row;
	}

	// Which stored sending account could be reused: the owner's own for personal, the tenant's for shared mailboxes.
	private function reuseSource(array $row): ?string
	{
		if ($row['type'] === 'personal') return (int)$row['owneruserid'] === $this->userId ? 'user_smtp' : null;
		return $this->admin ? 'client_smtp' : null;
	}

	/** Prefill for a new mailbox from data the system already has. */
	public function defaults(string $type): array
	{
		if ($type === 'personal') {
			if (!$this->canCreatePersonal()) throw new RuntimeException('MAIL_DENIED', 403);
			$user = $this->db->fetchRow('SELECT name, email, smtphost, smtpuser FROM user WHERE id = ? AND clientid = ?', [$this->userId, $this->clientId]) ?: [];
			$address = DEEC_Filter::isValidEmail((string)($user['smtpuser'] ?? '')) ? (string)$user['smtpuser'] : (string)($user['email'] ?? '');
			$name = (string)($user['name'] ?? '');
			$smtp = (string)($user['smtphost'] ?? '');
		} elseif ($type === 'shared' && $this->admin) {
			$config = $this->db->fetchRow('SELECT smtphost, smtpuser FROM config WHERE clientid = ? ORDER BY id LIMIT 1', [$this->clientId]) ?: [];
			$address = DEEC_Filter::isValidEmail((string)($config['smtpuser'] ?? '')) ? (string)$config['smtpuser'] : '';
			$name = '';
			$smtp = (string)($config['smtphost'] ?? '');
		} else throw new RuntimeException('MAIL_DENIED', 403);
		// The sending account name is used exactly as entered: account names are never assumed to be case-insensitive.
		return ['type' => $type, 'name' => $name, 'address' => strtolower($address), 'imaphost' => '', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => $address,
			'smtphost' => strtolower($smtp), 'reuse' => $this->smtpFor($type) !== null];
	}

	private function smtpFor(string $type): ?array
	{
		return Mail_Service_Account::smtp($this->db, ['type' => $type, 'owneruserid' => $this->userId, 'clientid' => $this->clientId], $type === 'personal' ? 'user_smtp' : 'client_smtp');
	}

	/**
	 * Finds the IMAP server for an address: the sending server, RFC 6186 records, imap.<domain> and mail.<domain>.
	 * Each candidate only gets a TLS handshake and CAPABILITY, never a login. @return array|null endpoint with reuse and oauth flags
	 */
	public function discover(string $type, string $address, float $deadline): ?array
	{
		$this->defaults($type);
		$address = strtolower(trim($address));
		if (!DEEC_Filter::isValidEmail($address)) return null;
		$domain = substr($address, strrpos($address, '@') + 1);
		$smtp = $this->smtpFor($type);
		$candidates = [];
		if ($smtp) {
			if (str_starts_with($smtp['host'], 'smtp.')) $candidates[] = ['host' => 'imap.' . substr($smtp['host'], 5), 'port' => 993, 'security' => 'tls'];
			$candidates[] = ['host' => $smtp['host'], 'port' => 993, 'security' => 'tls'];
		}
		$candidates = array_merge($candidates, DEEC_Mail_NetworkPolicy::services($domain), [['host' => 'imap.' . $domain, 'port' => 993, 'security' => 'tls'], ['host' => 'mail.' . $domain, 'port' => 993, 'security' => 'tls']]);
		$seen = [];
		foreach ($candidates as $candidate) {
			$host = DEEC_Mail_NetworkPolicy::host($candidate['host']);
			$key = $host . ':' . $candidate['port'] . ':' . $candidate['security'];
			if (!$host || isset($seen[$key]) || microtime(true) > $deadline - 1) continue;
			$seen[$key] = true;
			try {
				$imap = DEEC_Mail_Imap::open($host, (int)$candidate['port'], $candidate['security'], ['deadline' => min($deadline, microtime(true) + 8), 'connect' => 5]);
				$capabilities = $imap->capabilities();
				$imap->logout();
			} catch (DEEC_Mail_ImapException $exception) { continue; }
			$oauth = !in_array('AUTH=PLAIN', $capabilities, true) && in_array('LOGINDISABLED', $capabilities, true);
			$user = $smtp && strcasecmp($smtp['user'], $address) === 0 ? $smtp['user'] : $address;
			return ['imaphost' => $host, 'imapport' => (int)$candidate['port'], 'imapsecurity' => $candidate['security'], 'imapuser' => $user, 'oauth' => $oauth,
				'reuse' => Mail_Service_Account::reusable($smtp, $host, (int)$candidate['port'], $candidate['security'], $user)];
		}
		return null;
	}

	/**
	 * Creates or changes a mailbox. A connection test (login and EXAMINE) runs whenever the server or the
	 * credentials change; nothing is stored when it fails. @return array{id: int, tested: bool}
	 * @throws DomainException with a translation key for the form
	 */
	public function save(?int $id, string $type, array $input, string $remoteAddress): array
	{
		$existing = $id ? $this->managed($id) : null;
		if (!$existing) $this->defaults($type);
		$type = $existing['type'] ?? $type;
		$values = [
			'name' => trim((string)($input['name'] ?? '')),
			'address' => strtolower(trim((string)($input['address'] ?? ''))),
			'imaphost' => DEEC_Mail_NetworkPolicy::host((string)($input['imaphost'] ?? '')),
			'imapport' => filter_var($input['imapport'] ?? 993, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]),
			'imapsecurity' => in_array($input['imapsecurity'] ?? 'tls', ['tls', 'starttls'], true) ? (string)($input['imapsecurity'] ?? 'tls') : null,
			'imapuser' => trim((string)($input['imapuser'] ?? '')),
		];
		if ($values['name'] === '') $values['name'] = $values['address'];
		if (!DEEC_Filter::isValidEmail($values['address']) || strlen($values['address']) > 254) throw new DomainException('MAIL_SETUP_ADDRESS_INVALID');
		if (mb_strlen($values['name']) > 255 || preg_match('/[\x00-\x1f\x7f]/', $values['name'])) throw new DomainException('MAIL_SETUP_NAME_INVALID');
		if ($values['imapuser'] === '') $values['imapuser'] = $values['address'];
		if (strlen($values['imapuser']) > 255 || preg_match('/[\x00-\x1f\x7f]/', $values['imapuser'])) throw new DomainException('MAIL_SETUP_USER_INVALID');
		if (!$values['imaphost'] || !$values['imapport'] || !$values['imapsecurity']) throw new DomainException('MAIL_SETUP_SERVER_INVALID');
		if (!in_array($values['imapport'], DEEC_Mail_NetworkPolicy::settings()['ports'], true)) throw new DomainException('MAIL_STATUS_POLICY');
		$other = $this->db->fetchRow('SELECT id, type, owneruserid, deleted FROM mailbox WHERE clientid = ? AND address = ? AND id <> ?', [$this->clientId, $values['address'], (int)$id]);
		if ($other) {
			// A removed mailbox of the same kind and owner is restored together with its stored messages.
			$restorable = !$existing && (int)$other['deleted'] === 1 && $other['type'] === $type && ($type === 'shared' || (int)$other['owneruserid'] === $this->userId);
			if (!$restorable) throw new DomainException('MAIL_SETUP_ADDRESS_EXISTS');
			$id = (int)$other['id'];
			$existing = $this->db->fetchRow('SELECT ' . implode(', ', self::COLUMNS) . ' FROM mailbox WHERE clientid = ? AND id = ?', [$this->clientId, $id]);
		}

		// The credential source follows from the mailbox type; a submitted source name is never trusted.
		$reuse = !empty($input['reuse']);
		$password = (string)($input['password'] ?? '');
		$draft = $values + ['id' => (int)$id, 'clientid' => $this->clientId, 'type' => $type, 'owneruserid' => $type === 'personal' ? ($existing['owneruserid'] ?? $this->userId) : null];
		$endpointChanged = !$existing || array_intersect_key($existing, array_flip(['imaphost', 'imapport', 'imapsecurity', 'imapuser'])) != array_intersect_key($values, array_flip(['imaphost', 'imapport', 'imapsecurity', 'imapuser']));
		if ($reuse) {
			$source = $this->reuseSource($draft);
			$smtp = $source ? Mail_Service_Account::smtp($this->db, $draft, $source) : null;
			if (!$source || !Mail_Service_Account::reusable($smtp, $values['imaphost'], $values['imapport'], $values['imapsecurity'], $values['imapuser'])) throw new DomainException('MAIL_SETUP_PASSWORD_REQUIRED');
			$secret = $smtp['password'];
			$credentialChanged = $endpointChanged || ($existing['credentialsource'] ?? '') !== $source || !hash_equals((string)($existing['authfingerprint'] ?? ''), Mail_Service_Account::fingerprint($draft, $source, $smtp));
		} else {
			$source = 'imap';
			if ($password === '') {
				// The stored password is kept only for the endpoint it was entered for.
				if (!$existing || $existing['credentialsource'] !== 'imap' || $endpointChanged) throw new DomainException('MAIL_SETUP_PASSWORD_REQUIRED');
				try { $secret = Mail_Service_Account::password($this->db, $existing); } catch (DomainException $exception) { throw new DomainException('MAIL_SETUP_PASSWORD_REQUIRED'); }
				$credentialChanged = false;
			} else {
				if (strlen($password) > DEEC_Mail_Credentials::MAX_PASSWORD) throw new DomainException('MAIL_SETUP_PASSWORD_TOO_LONG');
				$secret = $password;
				$credentialChanged = true;
			}
		}

		unset($password);
		// Retrieved messages are identified by folder, UIDVALIDITY and UID, which another account may reuse. A changed server
		// or user name therefore keeps the mailbox only while nothing was retrieved yet, or when the server proves to hold
		// the same messages; otherwise the change is refused. A running retrieval of the mailbox finishes first.
		$accountChanged = $existing && ((string)$existing['imaphost'] !== $values['imaphost'] || (string)$existing['imapuser'] !== $values['imapuser']);
		$lock = $accountChanged ? Mail_Service_Sync::lock($this->clientId, (int)$id) : null;
		if ($lock && (int)$this->db->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]) !== 1) throw new DomainException('MAIL_SETUP_BUSY');
		try {
			$proof = $accountChanged ? $this->identity((int)$id) : null;
			return $this->store($id, $type, $existing, $values, $draft, $source, $secret, $smtp ?? null, $credentialChanged, $endpointChanged, $accountChanged && $proof === null, $proof, $remoteAddress);
		} finally {
			if ($lock) $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
		}
	}

	/**
	 * Proof that a changed server or account still holds the retrieved messages: the current UIDVALIDITY and the newest
	 * stored server copies of the INBOX or, when it holds none, of another retrieved folder. Null when nothing was
	 * retrieved yet in any folder. @throws DomainException when nothing could prove it
	 */
	private function identity(int $id): ?array
	{
		if (!$this->db->fetchOne('SELECT 1 FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND uidvalidity IS NOT NULL LIMIT 1', [$this->clientId, $id])) return null;
		$folders = $this->db->fetchPairs('SELECT name, uidvalidity FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND uidvalidity IS NOT NULL AND serverremoved IS NULL ORDER BY name = ? DESC, id',
			[$this->clientId, $id, Mail_Service_Sync::FOLDER]);
		foreach ($folders as $folder => $validity) {
			$messages = $this->db->fetchAll('SELECT uid, rawsize, rawsha256 FROM mailmessage WHERE clientid = ? AND mailboxid = ? AND folder = ? AND uidvalidity = ? AND serverremoved IS NULL ORDER BY uid DESC LIMIT 5',
				[$this->clientId, $id, (string)$folder, (int)$validity]);
			if ($messages) return ['folder' => (string)$folder, 'uidvalidity' => (int)$validity, 'messages' => $messages];
		}
		throw new DomainException('MAIL_SETUP_ACCOUNT_CHANGED');
	}

	/** Connection test and storage of save(); $reset clears the folder progress of the previous, message-free account. */
	private function store(?int $id, string $type, ?array $existing, array $values, array $draft, string $source, string $secret, ?array $smtp, bool $credentialChanged, bool $endpointChanged,
		bool $reset, ?array $proof, string $remoteAddress): array
	{
		// Checked before the connection test, so a password is never sent when it could not be stored afterwards.
		if ($source === 'imap' && $credentialChanged && !DEEC_Mail_Credentials::ready($this->db)) throw new DomainException('MAIL_SETUP_KEY_MISSING');
		$tested = $credentialChanged || $endpointChanged;
		if ($tested) {
			$limit = (new DEEC_Site_SubmissionLimiter())->consume($this->clientId, $this->userId, 'mail-connection-test', $remoteAddress, self::TEST_LIMIT, self::TEST_WINDOW);
			if (!$limit['allowed']) throw new DomainException('MAIL_SETUP_RATE_LIMITED');
			$failure = $this->test($values, $secret, microtime(true) + self::TEST_BUDGET, $proof);
			if ($failure === 'account_changed') throw new DomainException('MAIL_SETUP_ACCOUNT_CHANGED');
			if ($failure !== null) throw new DomainException('MAIL_STATUS_' . strtoupper($failure));
		}

		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			if ($reset) {
				// Skip marks and progress of the previous account in any folder must not hide messages of the new one; its
				// folder list is read again.
				$this->db->query('DELETE s FROM mailskip s JOIN mailfolder f ON f.clientid = s.clientid AND f.id = s.mailfolderid WHERE f.clientid = ? AND f.mailboxid = ?', [$this->clientId, (int)$id]);
				$this->db->update('mailfolder', ['uidvalidity' => null, 'uidnext' => null, 'servercount' => null, 'pendingcount' => null, 'skippedcount' => 0, 'ambiguouscount' => 0, 'lastsync' => null, 'fullsync' => null,
					'arrivaluid' => null, 'arrivalsince' => null, 'flagmodseq' => null, 'flagsync' => null, 'syncstatus' => null, 'failures' => 0, 'nextattempt' => null], ['clientid = ?' => $this->clientId, 'mailboxid = ?' => (int)$id]);
				$this->db->update('mailbox', ['foldersync' => null, 'folderpending' => 0], ['clientid = ?' => $this->clientId, 'id = ?' => (int)$id]);
			}
			$row = $values + ['modified' => $now, 'modifiedby' => $this->userId];
			if (!$existing) {
				$this->db->insert('mailbox', $row + ['clientid' => $this->clientId, 'type' => $type, 'owneruserid' => $draft['owneruserid'], 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId]);
				$id = (int)$this->db->lastInsertId();
				if ($type === 'personal') $this->db->insert('mailboxuser', ['clientid' => $this->clientId, 'mailboxid' => $id, 'userid' => $this->userId, 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId]);
				$this->log($id, 'created');
			} else {
				$this->db->update('mailbox', $row + ['deleted' => 0], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->log($id, (int)$existing['deleted'] === 1 ? 'restored' : 'updated');
			}
			$draft['id'] = $id;
			// Another mail account is another source: its enablement for AI hints ends, waiting checks are dropped.
			if ($existing && $existing['aimode'] !== 'off' && ((string)$existing['imaphost'] !== (string)$values['imaphost'] || (string)$existing['imapuser'] !== (string)$values['imapuser'])) {
				$this->db->update('mailbox', ['aimode' => 'off'], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->discardAi((int)$id, 'off');
				$this->log((int)$id, 'ai_account');
			}
			if ($credentialChanged) {
				$credential = $source === 'imap' ? DEEC_Mail_Credentials::encrypt($this->db, $this->clientId, $id, $secret) : ['credential' => null, 'credentialkey' => null];
				$fingerprint = Mail_Service_Account::fingerprint($draft, $source, $source === 'imap' ? Mail_Service_Account::own($draft) : $smtp);
				$this->db->update('mailbox', $credential + ['credentialsource' => $source, 'authfingerprint' => $fingerprint, 'authorizedby' => $this->userId, 'authorized' => $now],
					['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->log($id, $source === 'imap' ? 'credential_changed' : 'credential_authorized');
			}
			if ($tested) $this->db->update('mailbox', ['verified' => $now, 'syncenabled' => 1, 'syncblocked' => 0, 'syncstatus' => null, 'failures' => 0, 'nextattempt' => null, 'syncrequested' => $now],
				['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->db->commit();
		} catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
		unset($secret);
		return ['id' => $id, 'tested' => $tested];
	}

	/**
	 * Login, EXAMINE INBOX and LOGOUT within the budget; null on success, otherwise the failure category. With $proof the
	 * proof folder must also exist with the same UIDVALIDITY and hold byte-identical copies under the stored UIDs: at least
	 * one of them, and no different message under any of them (account_changed).
	 */
	private function test(array $endpoint, string $password, float $deadline, ?array $proof = null): ?string
	{
		try {
			$imap = DEEC_Mail_Imap::open($endpoint['imaphost'], (int)$endpoint['imapport'], $endpoint['imapsecurity'], ['deadline' => $deadline]);
			$imap->login($endpoint['imapuser'], $password);
			$state = $imap->examine();
			if ($proof) {
				if ($proof['folder'] !== Mail_Service_Sync::FOLDER) {
					try { $state = $imap->examine($proof['folder']); } catch (DEEC_Mail_ImapException $exception) { return $exception->category() === 'folder' ? 'account_changed' : $exception->category(); }
				}
				if ($state['uidvalidity'] !== $proof['uidvalidity']) return 'account_changed';
				$present = $imap->metadata(array_map('intval', array_column($proof['messages'], 'uid')));
				$matched = 0;
				foreach ($proof['messages'] as $message) {
					$meta = $present[(int)$message['uid']] ?? null;
					if (!$meta) continue;
					if ($meta['size'] !== (int)$message['rawsize'] || !hash_equals($message['rawsha256'], hash('sha256', $imap->body((int)$message['uid'])))) return 'account_changed';
					$matched++;
				}
				if (!$matched) return 'account_changed';
			}
			$imap->logout();
			return null;
		} catch (DEEC_Mail_ImapException $exception) { return $exception->category(); }
	}

	/** Re-authorizes the reuse of the sending password after the account or endpoint changed, if the rules still allow it. */
	public function confirm(int $id): void
	{
		$row = $this->managed($id);
		$source = (string)$row['credentialsource'];
		$smtp = in_array($source, ['user_smtp', 'client_smtp'], true) && $this->reuseSource($row) === $source ? Mail_Service_Account::smtp($this->db, $row, $source) : null;
		if (!Mail_Service_Account::reusable($smtp, (string)$row['imaphost'], (int)$row['imapport'], (string)$row['imapsecurity'], (string)$row['imapuser'])) throw new DomainException('MAIL_SETUP_PASSWORD_REQUIRED');
		$this->db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, $source, $smtp), 'authorizedby' => $this->userId, 'authorized' => gmdate('Y-m-d H:i:s'),
			'syncblocked' => 0, 'syncstatus' => null, 'failures' => 0, 'nextattempt' => null, 'syncrequested' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
		$this->log($id, 'reauthorized');
	}

	/** request (any role), pause (managers and administrators), resume and retry (managers). */
	public function act(int $id, string $action): void
	{
		$row = $this->find($id);
		$manager = $this->manages($this->row($id));
		$now = gmdate('Y-m-d H:i:s');
		if (empty($row['imaphost'])) throw new RuntimeException('MAIL_DENIED', 403);
		switch ($action) {
			case 'request':
				$this->db->update('mailbox', ['syncrequested' => $now], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				return;
			case 'pause':
				if (!$manager && $row['role'] !== 'admin') throw new RuntimeException('MAIL_DENIED', 403);
				$this->db->update('mailbox', ['syncenabled' => 0], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->log($id, 'paused');
				return;
			case 'resume':
			case 'retry':
				if (!$manager) throw new RuntimeException('MAIL_DENIED', 403);
				if ($action === 'resume' && !$row['verified']) throw new RuntimeException('MAIL_DENIED', 403);
				$this->db->update('mailbox', ['syncenabled' => 1, 'syncblocked' => 0, 'syncstatus' => null, 'failures' => 0, 'nextattempt' => null, 'syncrequested' => $now], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				$this->log($id, $action === 'resume' ? 'resumed' : 'retried');
				return;
		}
		throw new RuntimeException('MAIL_NOT_FOUND', 404);
	}

	/**
	 * Folders of the mailbox with their retrieval state, for the owner of a personal and administrators of a shared
	 * mailbox; null for everybody else. Folders no longer on the server are listed while messages are stored for them.
	 */
	public function folders(int $id): ?array
	{
		$row = $this->find($id);
		if (!($row['type'] === 'personal' ? $row['role'] === 'owner' : $this->admin) || empty($row['imaphost'])) return null;
		$folders = $this->db->fetchAll('SELECT f.* FROM mailfolder f WHERE f.clientid = ? AND f.mailboxid = ? AND (f.serverremoved IS NULL'
			. ' OR EXISTS (SELECT 1 FROM mailmessage m WHERE m.clientid = f.clientid AND m.mailboxid = f.mailboxid AND m.folder = f.name)) ORDER BY f.id', [$this->clientId, $id]);
		foreach ($folders as &$folder) $folder += ['enabled' => Mail_Service_Folders::enabled($row['type'], $folder), 'state' => Mail_Service_Folders::state($row, $folder)];
		return $folders;
	}

	/**
	 * Retrieves a folder from now on (personal: the owner asks for it; shared: an administrator releases it to the members)
	 * or stops it. Only folders the server listed; the INBOX is always retrieved. Stored messages are never removed.
	 */
	public function folder(int $id, int $folderId, bool $enable): void
	{
		$row = $this->row($id);
		// The owner decides about the folders of a personal mailbox (like requesting a retrieval, no setup permission needed).
		if (!($row['type'] === 'personal' ? (int)$row['owneruserid'] === $this->userId : $this->admin) || empty($row['imaphost'])) throw new RuntimeException('MAIL_DENIED', 403);
		$folder = $this->db->fetchRow('SELECT id, name, selectable FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND id = ? AND serverremoved IS NULL', [$this->clientId, $id, $folderId]);
		if (!$folder || $folder['name'] === Mail_Service_Folders::INBOX || !(int)$folder['selectable']) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$now = gmdate('Y-m-d H:i:s');
		$this->db->update('mailfolder', $enable ? ['syncenabled' => 1, 'syncrequested' => $now, 'failures' => 0, 'nextattempt' => null] : ['syncenabled' => 0, 'syncrequested' => null],
			['clientid = ?' => $this->clientId, 'id = ?' => $folderId]);
		// The worker takes up a requested folder with its next start.
		if ($enable) $this->db->update('mailbox', ['nextattempt' => null], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
		if ($row['type'] === 'shared') $this->log($id, $enable ? 'folder_released' : 'folder_withdrawn');
	}

	/**
	 * Hides the mailbox and stops retrieval; stored messages are kept. A personal mailbox also ends its owner's AI release
	 * and drops its checks, so restoring it needs a new release.
	 */
	public function remove(int $id): void
	{
		$row = $this->managed($id);
		$this->logged(function () use ($id, $row): void {
			$this->db->update('mailbox', ['deleted' => 1, 'syncenabled' => 0, 'modified' => gmdate('Y-m-d H:i:s'), 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->log($id, 'removed');
			Mail_Service_Ai::suggestions($this->db, $this->clientId, [$id], null);
			if ($row['type'] !== 'personal') return;
			$this->discardAi($id, 'off');
			if ($row['aimode'] === 'off') return;
			$this->db->update('mailbox', ['aimode' => 'off'], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->log($id, 'ai_removed');
		});
	}

	/** Members of a shared mailbox (administrators only). */
	public function members(int $id): array
	{
		$row = $this->sharedAdmin($id);
		return [
			// Deactivated, deleted and moved accounts stay listed, without access (DEEC_Mail_Access::context()), until removed.
			// Profile data only of accounts of this tenant: one moved to another tenant shows none from there (name null).
			'members' => $this->db->fetchAll('SELECT mu.userid AS id, u.name, u.email, mu.canwork, mu.cansend, mu.canmove, (u.id IS NOT NULL AND u.activated = 1 AND u.deleted = 0) AS active'
				. ' FROM mailboxuser mu LEFT JOIN user u ON u.id = mu.userid AND u.clientid = mu.clientid WHERE mu.clientid = ? AND mu.mailboxid = ? ORDER BY u.name IS NULL, u.name, mu.userid',
				[$this->clientId, (int)$row['id']]),
			'candidates' => $this->db->fetchAll('SELECT u.id, u.name FROM user u WHERE u.clientid = ? AND u.activated = 1 AND u.deleted = 0 AND NOT EXISTS (SELECT 1 FROM mailboxuser mu WHERE mu.clientid = ? AND mu.mailboxid = ? AND mu.userid = u.id) ORDER BY u.name, u.id',
				[$this->clientId, $this->clientId, (int)$row['id']]),
		];
	}

	private function sharedAdmin(int $id): array
	{
		$row = $this->row($id);
		if ($row['type'] !== 'shared' || !$this->admin) throw new RuntimeException($this->admin ? 'MAIL_DENIED' : 'MAIL_NOT_FOUND', $this->admin ? 403 : 404);
		return $row;
	}

	/**
	 * Membership changes; giving oneself access needs an explicit confirmation and is logged separately. A new member may
	 * also get the permissions to work on requests together ($canWork), to send ($canSend) and to move messages on the server
	 * ($canMove); an existing membership stays as it is. Only an
	 * effective change is logged, in the same transaction: repeated, parallel and void requests leave no entry. A removed
	 * member's AI checks (of existing, ticked and single messages) end in that transaction (Mail_Service_Ai::revoke()).
	 */
	public function member(int $id, int $userId, bool $add, bool $confirmSelf, bool $canWork = false, bool $canSend = false, bool $canMove = false): void
	{
		$this->sharedAdmin($id);
		if ($add) {
			// Only active users whose home tenant is this tenant; parent/child tenant sharing does not count.
			if (!$this->db->fetchOne('SELECT id FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$userId, $this->clientId])) throw new DomainException('MAIL_MEMBER_INVALID');
			if ($userId === $this->userId && !$confirmSelf) throw new DomainException('MAIL_MEMBER_SELF_CONFIRM');
		}
		$this->logged(function () use ($id, $userId, $add, $canWork, $canSend, $canMove): void {
			if (!$add) {
				if (!$this->db->delete('mailboxuser', ['clientid = ?' => $this->clientId, 'mailboxid = ?' => $id, 'userid = ?' => $userId])) return;
				$this->log($id, 'member_removed', $userId);
				Mail_Service_Ai::revoke($this->db, $this->clientId, $userId, $id, $this->userId);
				return;
			}
			// The send and move permissions come only with an explicit choice; an existing membership keeps its permissions.
			$added = $this->db->query('INSERT IGNORE INTO mailboxuser (clientid, mailboxid, userid, canwork, cansend, canmove, created, createdby) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
				[$this->clientId, $id, $userId, $canWork ? 1 : 0, $canSend ? 1 : 0, $canMove ? 1 : 0, date('Y-m-d H:i:s'), $this->userId])->rowCount();
			if (!$added) return;
			$this->log($id, $userId === $this->userId ? 'member_self_added' : 'member_added', $userId);
			if ($canWork) $this->log($id, 'member_work_granted', $userId);
			if ($canSend) $this->log($id, 'member_send_granted', $userId);
			if ($canMove) $this->log($id, 'member_move_granted', $userId);
		});
	}

	/**
	 * Permission of a member to work on requests together (take, finish, reopen, release, hand over); reading needs only
	 * the membership. Withdrawing it keeps the requests the member is responsible for: other editors can take them over;
	 * the member's AI checks of existing, ticked and single messages end (Mail_Service_Ai::revoke()).
	 */
	public function permission(int $id, int $userId, bool $canWork): void
	{
		$this->sharedAdmin($id);
		if ($canWork && !$this->db->fetchOne('SELECT id FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$userId, $this->clientId])) throw new DomainException('MAIL_MEMBER_INVALID');
		if ($this->db->fetchOne('SELECT 1 FROM mailboxuser WHERE clientid = ? AND mailboxid = ? AND userid = ?', [$this->clientId, $id, $userId]) === false) throw new DomainException('MAIL_MEMBER_INVALID');
		// The update itself decides whether the permission changes; a parallel or repeated request changes and logs nothing.
		$this->logged(function () use ($id, $userId, $canWork): void {
			if (!$this->db->update('mailboxuser', ['canwork' => $canWork ? 1 : 0], ['clientid = ?' => $this->clientId, 'mailboxid = ?' => $id, 'userid = ?' => $userId, 'canwork <> ?' => $canWork ? 1 : 0])) return;
			$this->log($id, $canWork ? 'member_work_granted' : 'member_work_revoked', $userId);
			if (!$canWork) Mail_Service_Ai::revoke($this->db, $this->clientId, $userId, $id, $this->userId);
		});
	}

	/**
	 * Permission of a member to send as the shared mailbox (new messages, replies, forwards). Separate from reading and
	 * working together; giving it to oneself needs an explicit confirmation. Only an effective change is logged. Withdrawing
	 * it ends the member's queued reply suggestions of the mailbox (Mail_Service_Ai::suggestions()).
	 */
	public function sending(int $id, int $userId, bool $canSend, bool $confirmSelf): void
	{
		$this->sharedAdmin($id);
		if ($canSend && !$this->db->fetchOne('SELECT id FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$userId, $this->clientId])) throw new DomainException('MAIL_MEMBER_INVALID');
		if ($this->db->fetchOne('SELECT 1 FROM mailboxuser WHERE clientid = ? AND mailboxid = ? AND userid = ?', [$this->clientId, $id, $userId]) === false) throw new DomainException('MAIL_MEMBER_INVALID');
		if ($canSend && $userId === $this->userId && !$confirmSelf) throw new DomainException('MAIL_MEMBER_SEND_SELF_CONFIRM');
		$this->logged(function () use ($id, $userId, $canSend): void {
			if (!$this->db->update('mailboxuser', ['cansend' => $canSend ? 1 : 0], ['clientid = ?' => $this->clientId, 'mailboxid = ?' => $id, 'userid = ?' => $userId, 'cansend <> ?' => $canSend ? 1 : 0])) return;
			$this->log($id, $canSend ? ($userId === $this->userId ? 'member_send_self' : 'member_send_granted') : 'member_send_revoked', $userId);
			if (!$canSend) Mail_Service_Ai::suggestions($this->db, $this->clientId, [$id], $userId);
		});
	}

	/**
	 * Permission of a member to move messages of the shared mailbox on the mail server (archive, junk, trash, back to the
	 * INBOX; Mail_Service_Move), which changes the mailbox for every member. Separate from reading, working together,
	 * sending and AI hints; a move already requested is checked again when it is executed. Only an effective change is logged.
	 */
	public function moving(int $id, int $userId, bool $canMove): void
	{
		$this->sharedAdmin($id);
		if ($canMove && !$this->db->fetchOne('SELECT id FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [$userId, $this->clientId])) throw new DomainException('MAIL_MEMBER_INVALID');
		if ($this->db->fetchOne('SELECT 1 FROM mailboxuser WHERE clientid = ? AND mailboxid = ? AND userid = ?', [$this->clientId, $id, $userId]) === false) throw new DomainException('MAIL_MEMBER_INVALID');
		$this->logged(function () use ($id, $userId, $canMove): void {
			if ($this->db->update('mailboxuser', ['canmove' => $canMove ? 1 : 0], ['clientid = ?' => $this->clientId, 'mailboxid = ?' => $id, 'userid = ?' => $userId, 'canmove <> ?' => $canMove ? 1 : 0]))
				$this->log($id, $canMove ? 'member_move_granted' : 'member_move_revoked', $userId);
		});
	}

	// The mailbox whose sender the user configures: a shared one as administrator, an own personal one with the edit permission.
	private function senderRow(int $id): array
	{
		$row = $this->row($id);
		if ($row['type'] === 'shared') $this->sharedAdmin($id);
		elseif (!$this->manages($row)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $this->db->fetchRow('SELECT * FROM mailbox WHERE clientid = ? AND id = ? AND deleted = 0', [$this->clientId, $id]);
	}

	/**
	 * Sender of a mailbox for who configures it (senderRow()): mode, address, name, signature, the account (never its
	 * password), whether it can be used now, and for a shared mailbox the users whose personal sending account uses this
	 * address (they cannot send personally with it until it is changed in their profile).
	 */
	public function sender(int $id): array
	{
		$row = $this->senderRow($id);
		try { Mail_Service_Compose::senderSmtp($this->db, $row); $problem = null; }
		catch (DomainException $exception) { $problem = $exception->getMessage(); }
		catch (RuntimeException $exception) { $problem = 'sender_password'; }
		$shared = $row['type'] === 'shared';
		$config = $shared ? ($this->db->fetchRow('SELECT id, clientid, smtphost, smtpport, smtpauth, smtpsecure, smtpuser, smtppass, smtpcredential FROM config WHERE clientid = ? ORDER BY id LIMIT 1', [$this->clientId]) ?: null) : null;
		$address = strtolower((string)($row['sendaddress'] ?: $row['address']));
		return ['mode' => $row['sendmode'], 'address' => $address, 'name' => (string)$row['sendername'], 'signature' => (string)$row['sendsignature'], 'smtphost' => (string)$row['smtphost'],
			'smtpport' => $row['smtpport'] !== null ? (int)$row['smtpport'] : 465, 'smtpsecure' => (string)($row['smtpsecure'] ?: 'ssl'), 'smtpuser' => (string)$row['smtpuser'],
			'password' => $row['sendmode'] === 'own' ? DEEC_Mail_Smtp::state('mailbox', $row) : 'none', 'problem' => $problem, 'authorized' => $row['sendauthorized'], 'shared' => $shared,
			'client' => $config && ($endpoint = DEEC_Mail_Smtp::endpoint('client', $config)) ? ['host' => $endpoint['host'], 'user' => $endpoint['user'], 'state' => DEEC_Mail_Smtp::state('client', $config)] : null,
			'sentcopy' => (int)$row['sentcopy'], 'sentfolderid' => $row['sentfolderid'] !== null ? (int)$row['sentfolderid'] : null,
			'conflicts' => $shared ? $this->db->fetchCol('SELECT name FROM user WHERE clientid = ? AND deleted = 0 AND LOWER(TRIM(smtpuser)) = ? ORDER BY name', [$this->clientId, $address]) : []];
	}

	/**
	 * Configures the sender of a mailbox (senderRow()): mode '' (none), 'client' (the tenant account, approved for its
	 * current endpoint; shared mailboxes only) or 'own' (an account for this mailbox; its password is stored only
	 * encrypted and bound to the endpoint). A connection test (login without sending) runs before an account is stored
	 * or approved. @throws DomainException with a translation key for the form
	 */
	public function saveSender(int $id, array $input, string $remoteAddress): void
	{
		$row = $this->senderRow($id);
		[$values, $password, $test] = $this->senderValues($row, $input, $remoteAddress);
		if ($password !== null) $values['smtpcredential'] = DEEC_Mail_Smtp::seal($this->db, 'mailbox', array_merge($row, $values), $password);
		unset($password);
		$now = gmdate('Y-m-d H:i:s');
		$this->logged(function () use ($id, $values, $now, $test, $row): void {
			if ($values['sendmode'] === null) {
				$this->db->update('mailbox', $values, ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
				if ($row['sendmode'] !== null) $this->log($id, 'sender_removed');
				return;
			}
			$this->db->update('mailbox', $values + ($test ? ['sendauthorized' => $now, 'sendauthorizedby' => $this->userId] : []) + ['modified' => $now, 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->log($id, $test ? 'sender_' . $values['sendmode'] : 'sender_updated');
		});
	}

	/**
	 * A further personal sender without a mailbox on an IMAP server: an own personal mailbox holding only its sending
	 * account (address, name, signature, server and password), tested before anything is stored. The profile's account
	 * stays the user's default sender. @return int the new mailbox
	 * @throws DomainException with a translation key for the form
	 */
	public function createSender(array $input, string $remoteAddress): int
	{
		if (!$this->canCreatePersonal()) throw new RuntimeException('MAIL_DENIED', 403);
		$address = strtolower(trim((string)($input['sendaddress'] ?? '')));
		$row = ['id' => 0, 'clientid' => $this->clientId, 'type' => 'personal', 'owneruserid' => $this->userId, 'address' => $address, 'sendmode' => null, 'sendbinding' => null,
			'smtphost' => null, 'smtpport' => null, 'smtpsecure' => null, 'smtpuser' => null, 'smtpcredential' => null];
		// The address names the mailbox once (also a removed one), like every mailbox of the tenant.
		if (DEEC_Filter::isValidEmail($address) && $this->db->fetchOne('SELECT 1 FROM mailbox WHERE clientid = ? AND LOWER(address) = ? LIMIT 1', [$this->clientId, $address])) throw new DomainException('MAIL_SENDER_ADDRESS_FOREIGN');
		[$values, $password] = $this->senderValues($row, ['sendmode' => 'own'] + $input, $remoteAddress);
		$now = gmdate('Y-m-d H:i:s');
		$this->db->beginTransaction();
		try {
			$this->db->insert('mailbox', ['clientid' => $this->clientId, 'name' => $values['sendername'] ?? $address, 'address' => $address, 'type' => 'personal', 'owneruserid' => $this->userId,
				'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId, 'modified' => $now, 'modifiedby' => $this->userId]);
			$id = (int)$this->db->lastInsertId();
			$this->db->insert('mailboxuser', ['clientid' => $this->clientId, 'mailboxid' => $id, 'userid' => $this->userId, 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId]);
			$values['smtpcredential'] = DEEC_Mail_Smtp::seal($this->db, 'mailbox', array_merge($row, $values, ['id' => $id]), (string)$password);
			$this->db->update('mailbox', $values + ['sendauthorized' => $now, 'sendauthorizedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->log($id, 'created');
			$this->log($id, 'sender_own');
			$this->db->commit();
		} catch (Throwable $exception) {
			$this->db->rollBack();
			$previous = $exception->getPrevious();
			// A parallel request took the address first.
			if ($exception instanceof Zend_Db_Statement_Exception && $previous instanceof PDOException && (int)($previous->errorInfo[1] ?? 0) === 1062) throw new DomainException('MAIL_SENDER_ADDRESS_FOREIGN');
			throw $exception;
		}
		unset($password);
		return $id;
	}

	/**
	 * Checked sender settings of saveSender() and createSender(), the connection test included when the account or its
	 * approval changes. @return array{0: array, 1: ?string, 2: bool} columns, a new password to seal (never stored as
	 * such), whether it was tested
	 */
	private function senderValues(array $row, array $input, string $remoteAddress): array
	{
		$mode = (string)($input['sendmode'] ?? '');
		if (!in_array($mode, $row['type'] === 'shared' ? ['', 'client', 'own'] : ['', 'own'], true)) throw new DomainException('MAIL_SENDER_INVALID');
		if ($mode === '') return [['sendmode' => null, 'sendaddress' => null, 'sendername' => null, 'sendsignature' => null, 'smtphost' => null, 'smtpport' => null, 'smtpsecure' => null, 'smtpuser' => null,
			'smtpcredential' => null, 'sendbinding' => null, 'sendauthorized' => null, 'sendauthorizedby' => null], null, false];
		$address = strtolower(trim((string)($input['sendaddress'] ?? ''))) ?: strtolower((string)$row['address']);
		$name = trim((string)($input['sendername'] ?? ''));
		$signature = trim(DEEC_Mail_Html::sanitize((string)($input['sendsignature'] ?? ''))['html']);
		if (!DEEC_Filter::isValidEmail($address) || strlen($address) > 254 || !filter_var($address, FILTER_VALIDATE_EMAIL)) throw new DomainException('MAIL_SETUP_ADDRESS_INVALID');
		if (mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name)) throw new DomainException('MAIL_SETUP_NAME_INVALID');
		if (strlen($signature) > 20000) throw new DomainException('MAIL_SENDER_SIGNATURE_TOO_LONG');
		// The address of another mailbox is never borrowed: it belongs to its owner or its own members.
		if ($this->db->fetchOne('SELECT 1 FROM mailbox WHERE clientid = ? AND id <> ? AND deleted = 0 AND (LOWER(address) = ? OR LOWER(sendaddress) = ?) LIMIT 1', [$this->clientId, (int)$row['id'], $address, $address]))
			throw new DomainException('MAIL_SENDER_ADDRESS_FOREIGN');
		$values = ['sendmode' => $mode, 'sendaddress' => $address, 'sendername' => $name !== '' ? $name : null, 'sendsignature' => $signature !== '' ? $signature : null];
		$sealing = null;
		if ($mode === 'client') {
			$config = $this->db->fetchRow('SELECT id, clientid, smtphost, smtpport, smtpauth, smtpsecure, smtpuser, smtppass, smtpcredential FROM config WHERE clientid = ? ORDER BY id LIMIT 1', [$this->clientId]);
			try { $smtp = $config ? DEEC_Mail_Smtp::config('client', $config) : null; }
			catch (DomainException | InvalidArgumentException $exception) { throw new DomainException('MAIL_SENDER_CLIENT_MISSING'); }
			catch (RuntimeException $exception) { throw new DomainException('MAIL_SETUP_KEY_MISSING'); }
			if (!$smtp || !$smtp['auth']) throw new DomainException('MAIL_SENDER_CLIENT_MISSING');
			$values += ['sendbinding' => Mail_Service_Compose::binding(DEEC_Mail_Smtp::endpoint('client', $config)), 'smtphost' => null, 'smtpport' => null, 'smtpsecure' => null, 'smtpuser' => null, 'smtpcredential' => null];
			$test = $row['sendmode'] !== 'client' || !hash_equals((string)$row['sendbinding'], $values['sendbinding']) || !empty($input['test']);
		} else {
			$own = ['smtphost' => DEEC_Mail_NetworkPolicy::host((string)($input['smtphost'] ?? '')), 'smtpport' => filter_var($input['smtpport'] ?? 465, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]),
				'smtpauth' => 1, 'smtpsecure' => in_array($input['smtpsecure'] ?? 'ssl', ['ssl', 'tls'], true) ? (string)($input['smtpsecure'] ?? 'ssl') : null, 'smtpuser' => trim((string)($input['smtpuser'] ?? ''))];
			if (!$own['smtphost'] || !$own['smtpport'] || !$own['smtpsecure'] || $own['smtpuser'] === '' || strlen($own['smtpuser']) > 255 || preg_match('/[\x00-\x1f\x7f]/', $own['smtpuser'])) throw new DomainException('MAIL_SENDER_SERVER_INVALID');
			$password = (string)($input['smtppass'] ?? '');
			if ($password === '') {
				// The stored password only for the endpoint it was entered for.
				try { $password = DEEC_Mail_Smtp::password('mailbox', array_merge($row, $own, ['sendmode' => 'own'])); }
				catch (DomainException $exception) { throw new DomainException('MAIL_SENDER_PASSWORD_REQUIRED'); }
				catch (RuntimeException $exception) { throw new DomainException('MAIL_SETUP_KEY_MISSING'); }
			} else {
				if (strlen($password) > DEEC_Mail_Credentials::MAX_PASSWORD) throw new DomainException('MAIL_SETUP_PASSWORD_TOO_LONG');
				// Checked before the connection test, so a password is never sent when it could not be stored afterwards.
				if (!DEEC_Mail_Credentials::ready($this->db)) throw new DomainException('MAIL_SETUP_KEY_MISSING');
				$sealing = $password;
			}
			$smtp = ['host' => $own['smtphost'], 'port' => (int)$own['smtpport'], 'secure' => $own['smtpsecure'], 'username' => $own['smtpuser'], 'password' => $password, 'auth' => true];
			unset($password);
			$values += $own + ['sendbinding' => null];
			$test = $sealing !== null || $row['sendmode'] !== 'own' || array_intersect_key($row, $own) != $own || !empty($input['test']);
		}
		if ($test) {
			$limit = (new DEEC_Site_SubmissionLimiter())->consume($this->clientId, $this->userId, 'mail-connection-test', $remoteAddress, self::TEST_LIMIT, self::TEST_WINDOW);
			if (!$limit['allowed']) throw new DomainException('MAIL_SETUP_RATE_LIMITED');
			$failure = DEEC_Email::testConnection($smtp);
			unset($smtp);
			if ($failure !== null) throw new DomainException($failure);
		}
		return [$values, $sealing, $test];
	}

	/**
	 * Copy of sent messages in the Sent folder on the mail server (default off): the owner decides for a personal, an
	 * administrator for a shared mailbox. $folderId names a folder chosen explicitly (never the INBOX); without it the
	 * folder the server marks as Sent is used.
	 */
	public function sentCopy(int $id, bool $enable, ?int $folderId): void
	{
		$row = $this->row($id);
		if (!($row['type'] === 'personal' ? (int)$row['owneruserid'] === $this->userId : $this->admin) || empty($row['imaphost'])) throw new RuntimeException('MAIL_DENIED', 403);
		if ($folderId !== null && !$this->db->fetchOne('SELECT 1 FROM mailfolder WHERE clientid = ? AND mailboxid = ? AND id = ? AND selectable = 1 AND serverremoved IS NULL AND name <> ?',
			[$this->clientId, $id, $folderId, Mail_Service_Folders::INBOX])) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->logged(function () use ($id, $enable, $folderId): void {
			if ($this->db->update('mailbox', ['sentcopy' => $enable ? 1 : 0, 'sentfolderid' => $enable ? $folderId : null], ['clientid = ?' => $this->clientId, 'id = ?' => $id]))
				$this->log($id, $enable ? 'sentcopy_on' : 'sentcopy_off');
		});
	}

	// Who decides about the AI hints of a mailbox: tenant administrators for a shared one, the owner alone for a personal
	// mailbox with a mail account (a further sender without one has no messages).
	private function aiOwner(array $row): bool
	{
		return $row['type'] === 'shared' ? $this->admin : (int)$row['owneruserid'] === $this->userId && !empty($row['imaphost']);
	}

	/**
	 * AI setting of a mailbox for who decides about it (aiOwner()), otherwise null: the mode in effect (find()), whether
	 * the tenant's access can be used now and why not (missing: never set up, off: switched off or its key removed,
	 * stopped: stopped by the operator of the installation), and whether this user can change the access; reply: replies
	 * are prepared without a request here (reply()), company: the company allows that.
	 * @return array{mode: string, personal: bool, available: bool, reason: ?string, setup: bool, reply: bool, company: bool}|null
	 */
	public function aiSetting(array $mailbox): ?array
	{
		if (!$this->aiOwner($mailbox)) return null;
		$access = Mail_Service_Ai::access($this->db, $this->clientId);
		$reason = $access['active'] ? null : ($access['source'] === null ? 'missing' : (Mail_Service_Ai::settings()['stop'] !== null && $access['enabled'] && $access['stored'] ? 'stopped' : 'off'));
		return ['mode' => (string)$mailbox['aimode'], 'personal' => $mailbox['type'] === 'personal', 'available' => $reason === null, 'reason' => $reason, 'setup' => $this->admin && Admin_Service_Ai::current() !== null,
			'reply' => (bool)(int)$mailbox['autosuggest'], 'company' => $access['autosuggest']];
	}

	/**
	 * AI hints of a mailbox: off, manual (on request of an editor of a shared, of the owner of a personal mailbox) or auto
	 * (new arrivals of the INBOX are checked as they arrive). Administrators decide for a shared mailbox, only the owner
	 * for a personal one. Turning them on needs the confirmation that subject and shortened text of messages are sent to
	 * Anthropic, and the tenant's access in use; turning them off is always possible. The change is decided under the lock
	 * of the mailbox against the mode in effect: one the owner of a personal mailbox did not release counts as off, so it
	 * needs the confirmation and all its old checks are dropped. A mode that no longer covers waiting or running checks
	 * drops them, so nothing old is sent later; results stay stored and are not shown while off. Each effective change is
	 * logged with who made it and the time; for a personal mailbox that entry is the owner's release (Mail_Service_Ai::released()).
	 * @throws DomainException MAIL_AI_CONFIRM without the confirmation, MAIL_AI_UNAVAILABLE without a usable access
	 */
	public function ai(int $id, string $mode, bool $confirm): void
	{
		$row = $this->row($id);
		if ($row['type'] === 'shared') $this->sharedAdmin($id);
		// A personal mailbox: unknown (404) to whoever may not see it at all, refused to everyone but its owner.
		elseif (!$this->aiOwner($this->find($id) + $row)) throw new RuntimeException('MAIL_DENIED', 403);
		if (!in_array($mode, Mail_Service_Ai::MODES, true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$this->logged(function () use ($id, $mode, $confirm): void {
			$this->db->fetchOne('SELECT id FROM mailbox WHERE clientid = ? AND id = ? FOR UPDATE', [$this->clientId, $id]);
			$row = $this->db->fetchRow('SELECT b.type, b.aimode, ' . Mail_Service_Ai::released() . ' AS aireleased FROM mailbox b WHERE b.clientid = ? AND b.id = ? AND b.deleted = 0', [$this->clientId, $id]);
			if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$current = (int)$row['aireleased'] ? (string)$row['aimode'] : 'off';
			if ($mode === $current) return;
			if ($mode !== 'off' && !Mail_Service_Ai::access($this->db, $this->clientId)['active']) throw new DomainException('MAIL_AI_UNAVAILABLE');
			if ($mode !== 'off' && $current === 'off' && !$confirm) throw new DomainException('MAIL_AI_CONFIRM');
			$this->db->update('mailbox', ['aimode' => $mode, 'modified' => gmdate('Y-m-d H:i:s'), 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			$this->discardAi($id, $current === 'off' ? 'off' : $mode);
			$this->log($id, 'ai_' . $mode);
		});
	}

	/**
	 * Replies prepared without a request in this mailbox (Mail_Service_Suggest::run(), prepare): on or off, decided by who
	 * decides about its AI hints (aiOwner(): administrators for a shared, the owner alone for a personal mailbox), under
	 * the lock of the mailbox. On only while its hints are on (and released) and the tenant's access is in use; it works
	 * only while the company allows it too. Switching the hints off switches it off as well (discardAi()). Off ends the
	 * prepared suggestions still waiting. Each effective change is logged (reply_on, reply_off).
	 * @throws DomainException MAIL_AI_UNAVAILABLE
	 */
	public function reply(int $id, bool $on): void
	{
		$row = $this->row($id);
		if ($row['type'] === 'shared') $this->sharedAdmin($id);
		elseif (!$this->aiOwner($this->find($id) + $row)) throw new RuntimeException('MAIL_DENIED', 403);
		$this->logged(function () use ($id, $on): void {
			$this->db->fetchOne('SELECT id FROM mailbox WHERE clientid = ? AND id = ? FOR UPDATE', [$this->clientId, $id]);
			$row = $this->db->fetchRow('SELECT b.aimode, b.autosuggest, ' . Mail_Service_Ai::released() . ' AS aireleased FROM mailbox b WHERE b.clientid = ? AND b.id = ? AND b.deleted = 0', [$this->clientId, $id]);
			if (!$row) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if ((bool)(int)$row['autosuggest'] === $on) return;
			if ($on && (!(int)$row['aireleased'] || $row['aimode'] === 'off' || !Mail_Service_Ai::access($this->db, $this->clientId)['active'])) throw new DomainException('MAIL_AI_UNAVAILABLE');
			$this->db->update('mailbox', ['autosuggest' => $on ? 1 : 0, 'modified' => gmdate('Y-m-d H:i:s'), 'modifiedby' => $this->userId], ['clientid = ?' => $this->clientId, 'id = ?' => $id]);
			if (!$on) Mail_Service_Suggest::stop($this->db, $this->clientId, $id);
			$this->log($id, $on ? 'reply_on' : 'reply_off');
		});
	}

	// Drops the checks of a mailbox that its new mode no longer covers: all when off (also stopping its checks of existing
	// messages, ending its queued reply suggestions and switching off the preparation of replies), the automatic ones when
	// on request.
	private function discardAi(int $id, string $mode): void
	{
		if ($mode === 'auto') return;
		$now = gmdate('Y-m-d H:i:s');
		if ($mode === 'off') {
			if ($this->db->update('mailbox', ['autosuggest' => 0], ['clientid = ?' => $this->clientId, 'id = ?' => $id, 'autosuggest = ?' => 1])) $this->log($id, 'reply_off');
			$this->db->query("UPDATE mailaibulk SET state = 'stopped', finished = ?, finishedby = ? WHERE clientid = ? AND mailboxid = ? AND state = 'active'", [$now, $this->userId, $this->clientId, $id]);
			Mail_Service_Ai::suggestions($this->db, $this->clientId, [$id], null);
		}
		$this->db->query("UPDATE mailai SET state = 'discarded', error = 'mode', detail = NULL, finished = ? WHERE clientid = ? AND mailboxid = ? AND state IN ('queued', 'waiting', 'running')" . ($mode === 'manual' ? " AND origin = 'auto'" : ''),
			[$now, $this->clientId, $id]);
	}

	// A membership change and its log entries are stored together or not at all.
	private function logged(callable $change): void
	{
		$this->db->beginTransaction();
		try { $change(); $this->db->commit(); }
		catch (Throwable $exception) { $this->db->rollBack(); throw $exception; }
	}

	/** Audit trail without secrets, for administrators and the owner of a personal mailbox. */
	public function history(int $id): array
	{
		$row = $this->find($id);
		if (!in_array($row['role'], ['owner', 'admin'], true)) return [];
		// The AI choices of a personal mailbox belong to its owner. Names only of accounts of this tenant: an account moved
		// to another tenant shows no profile data from there.
		return $this->db->fetchAll('SELECT l.action, l.created, l.userid, a.name AS actorname, m.name AS username FROM mailboxlog l'
			. ' LEFT JOIN user a ON a.id = l.actor AND a.clientid = l.clientid LEFT JOIN user m ON m.id = l.userid AND m.clientid = l.clientid'
			. ' WHERE l.clientid = ? AND l.mailboxid = ?' . ($row['type'] === 'personal' && $row['role'] !== 'owner' ? " AND l.action NOT LIKE 'ai\\_%' AND l.action NOT LIKE 'reply\\_%'" : '') . ' ORDER BY l.id DESC LIMIT 100', [$this->clientId, $id]);
	}

	private function log(int $mailboxId, string $action, ?int $userId = null): void
	{
		$this->db->insert('mailboxlog', ['clientid' => $this->clientId, 'mailboxid' => $mailboxId, 'action' => $action, 'userid' => $userId, 'actor' => $this->userId, 'created' => gmdate('Y-m-d H:i:s')]);
	}
}
