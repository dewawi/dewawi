<?php

class DEEC_Emailsuppression
{
	private $db;
	private array $locks = [];

	public function __construct($connection)
	{
		if ($connection instanceof Zend_Db_Adapter_Abstract) $connection = $connection->getConnection();
		if (!$connection instanceof PDO && !$connection instanceof mysqli) throw new RuntimeException('Email database context is missing');
		$this->db = $connection;
	}

	public static function trimAddress(string $email): string
	{
		$email = preg_replace('/^[[:space:]]+|[[:space:]]+$/u', '', $email);
		if ($email === null) throw new InvalidArgumentException('Invalid email encoding');
		return $email;
	}

	public static function normalize(string $email): string
	{
		$email = self::trimAddress($email);
		if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid email recipient');
		return strtolower($email);
	}

	public static function sqlAddress(string $column): string
	{
		return "LOWER(REGEXP_REPLACE($column, '^[[:space:]]+|[[:space:]]+$', ''))";
	}

	public static function blockedMessageKey(string $reason): string
	{
		return in_array($reason, ['MESSAGES_EMAIL_BLOCKED_SUPPRESSED', 'MESSAGES_EMAIL_BLOCKED_DELIVERY', 'MESSAGES_EMAIL_BLOCKED_CONTEXT', 'MESSAGES_EMAIL_BLOCKED_SUPPRESSION_UNAVAILABLE', 'MESSAGES_EMAIL_BLOCKED_RECIPIENT', 'MESSAGES_EMAIL_BLOCKED_SHARED'], true) ? $reason : 'MESSAGES_EMAIL_BLOCKED';
	}

	public static function compatibilityData($adapter, int $clientId, array $data): array
	{
		unset($data['suppressed'], $data['suppressionreason'], $data['suppresseddate']);
		if (!array_key_exists('email', $data)) return $data;
		$row = $data['email'] === null ? null : $adapter->fetchRow('SELECT active, reason, suppressedat FROM email_suppression WHERE clientid = ? AND email = '.self::sqlAddress('?'), [$clientId, $data['email']]);
		$data['suppressed'] = !empty($row['active']) ? 1 : 0;
		$data['suppressionreason'] = $data['suppressed'] ? $row['reason'] : null;
		$data['suppresseddate'] = $data['suppressed'] ? $row['suppressedat'] : null;
		return $data;
	}

	private static function transactionAddress(string $email): string
	{
		$email = self::trimAddress($email);
		$parts = explode('@', (string)$email);
		if (count($parts) === 2 && preg_match('/[^\x00-\x7f]/', $parts[1]) && function_exists('idn_to_ascii')) {
			// Match PHMailer's non-transitional IDNA conversion for transaction envelopes.
			$domain = idn_to_ascii(
				$parts[1],
				IDNA_DEFAULT | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ | IDNA_NONTRANSITIONAL_TO_ASCII,
				INTL_IDNA_VARIANT_UTS46
			);
			if ($domain !== false) $email = $parts[0].'@'.$domain;
		}
		return self::normalize((string)$email);
	}

	public function query(string $sql, array $params = []): array
	{
		$statement = $this->db->prepare($sql);
		if (!$statement) throw new RuntimeException('Email protection query failed');
		if ($this->db instanceof mysqli) {
			if ($params) $statement->bind_param(str_repeat('s', count($params)), ...$params);
			if (!$statement->execute()) throw new RuntimeException('Email protection query failed');
			$result = $statement->get_result();
			$rows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
			$statement->close();
			return $rows;
		}
		if (!$statement->execute($params)) throw new RuntimeException('Email protection query failed');
		return $statement->columnCount() ? $statement->fetchAll(PDO::FETCH_ASSOC) : [];
	}

	public function ready(): void
	{
		$row = $this->query('SELECT version FROM email_suppression_state WHERE id = 1')[0] ?? null;
		if (!$row || (int)$row['version'] !== 1) throw new RuntimeException('Email suppression migration is incomplete');
		// A readiness marker alone must not hide a partial or incompatible table definition.
		$this->query('SELECT clientid, email, active, reason, suppressedat, suppressedby, releasedat, releasedby, releasereason FROM email_suppression LIMIT 0');
		$this->query('SELECT id, clientid, email, action, reason, created, createdby FROM email_suppression_event LIMIT 0');
		$this->query('SELECT purpose, senderclientid FROM emailmessage LIMIT 0');
		$indexes = $this->query('SHOW INDEX FROM email_suppression WHERE Key_name = "PRIMARY"');
		if (array_column($indexes, 'Column_name') !== ['clientid', 'email']) throw new RuntimeException('Email suppression key is missing');
		$columns = array_column($this->query('SHOW FULL COLUMNS FROM email_suppression'), null, 'Field');
		if ($columns['email']['Type'] !== 'varchar(254)' || $columns['email']['Collation'] !== 'utf8mb4_bin' || $columns['email']['Null'] !== 'NO'
			|| !preg_match('/^int(?:\(11\))?$/', $columns['clientid']['Type']) || $columns['clientid']['Null'] !== 'NO'
			|| !preg_match('/^tinyint(?:\(1\))?$/', $columns['active']['Type']) || $columns['active']['Null'] !== 'NO') throw new RuntimeException('Email suppression columns are incompatible');
		$messageColumns = array_column($this->query('SHOW COLUMNS FROM emailmessage'), null, 'Field');
		if ($messageColumns['purpose']['Type'] !== 'varchar(16)' || !preg_match('/^int(?:\(11\))?$/', $messageColumns['senderclientid']['Type'])) throw new RuntimeException('Email purpose columns are incompatible');
		$engines = $this->query('SELECT ENGINE FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ("email_suppression", "email_suppression_event", "email_suppression_state")');
		if (count($engines) !== 3 || array_unique(array_column($engines, 'ENGINE')) !== ['InnoDB']) throw new RuntimeException('Email suppression requires transactional tables');
	}

	public function status(int $clientId, string $email): ?array
	{
		if ($clientId <= 0) throw new RuntimeException('Email tenant context is missing');
		$row = $this->query('SELECT * FROM email_suppression WHERE clientid = ? AND email = ?', [$clientId, self::normalize($email)])[0] ?? null;
		if ($row && (!in_array((string)$row['active'], ['0', '1'], true)
			|| (!$row['active'] && (empty($row['releasedat']) || empty($row['releasedby']) || trim((string)$row['releasereason']) === '')))) throw new RuntimeException('Email suppression state is inconsistent');
		if ($row && !$row['active'] && !$this->query('SELECT id FROM email_suppression_event WHERE clientid = ? AND email = ? AND action = \'release\' AND createdby = ? AND reason = ? AND created >= ? LIMIT 1', [$clientId, $row['email'], $row['releasedby'], $row['releasereason'], $row['releasedat']])) throw new RuntimeException('Email release audit evidence is missing');
		return $row;
	}

	/**
	 * How an active suppression applies to correspondence a user writes in the mail module (purpose 'correspondence'):
	 * null without an active suppression; 'marketing' when only marketing was refused (manual or unsubscribe) since the
	 * last documented release, so the message may be sent; 'blocked' for bounces, complaints, unknown reasons or a state
	 * without its audit events. A later unsubscribe never weakens an earlier bounce or complaint: the events since the
	 * last release count, not only the reason stored last.
	 */
	public function correspondence(int $clientId, string $email): ?string
	{
		$row = $this->status($clientId, $email);
		if (empty($row['active'])) return null;
		$released = (int)($this->query('SELECT MAX(id) AS id FROM email_suppression_event WHERE clientid = ? AND email = ? AND action = \'release\'', [$clientId, $row['email']])[0]['id'] ?? 0);
		$reasons = array_column($this->query('SELECT reason FROM email_suppression_event WHERE clientid = ? AND email = ? AND action = \'suppress\' AND id > ?', [$clientId, $row['email'], $released]), 'reason');
		$marketing = ['manual', 'unsubscribe'];
		return $reasons && in_array($row['reason'], $marketing, true) && !array_diff($reasons, $marketing) ? 'marketing' : 'blocked';
	}

	public function assertMarketingScope(int $senderId, int $storageId): void
	{
		$client = $this->query('SELECT id, parentid FROM client WHERE id = ? AND deleted = 0', [$senderId])[0] ?? null;
		if (!$client || $senderId <= 0 || $storageId <= 0) throw new RuntimeException('Marketing sender context is unavailable');
		if (!empty($client['parentid']) || $senderId !== $storageId) throw new RuntimeException('Shared marketing scope requires an explicit policy', 1001);
	}

	private function lock(int $clientId, array $emails): void
	{
		$database = $this->query('SELECT DATABASE() AS db')[0]['db'];
		$keys = [];
		foreach ($emails as $email) $keys[] = hash('sha256', $database.'|email|'.$clientId.'|'.self::normalize($email));
		sort($keys, SORT_STRING);
		foreach (array_unique($keys) as $key) {
			if ((int)($this->query('SELECT GET_LOCK(?, 10) AS acquired', [$key])[0]['acquired'] ?? 0) !== 1) throw new RuntimeException('Email protection lock is unavailable');
			$this->locks[] = $key;
		}
	}

	private function unlock(): void
	{
		foreach (array_reverse($this->locks) as $key) {
			try { $this->query('SELECT RELEASE_LOCK(?)', [$key]); }
			catch (Throwable $exception) { error_log('Email protection lock release failed'); }
		}
		$this->locks = [];
	}

	public function suppress(int $clientId, string $email, string $reason, int $actor = 0): void
	{
		if (!in_array($reason, ['manual', 'unsubscribe', 'bounce', 'complaint'], true)) throw new InvalidArgumentException('Invalid email suppression reason');
		$this->change($clientId, $email, true, $reason, $actor);
	}

	public function release(int $clientId, string $email, string $reason, int $actor): void
	{
		if ($actor <= 0 || trim($reason) === '' || strlen($reason) > 255) throw new InvalidArgumentException('An explicit release reason and user are required');
		$this->change($clientId, $email, false, trim($reason), $actor);
	}

	private function change(int $clientId, string $email, bool $active, string $reason, int $actor): void
	{
		$email = self::normalize($email);
		$transaction = false;
		try {
			$this->lock($clientId, [$email]);
			$this->ready();
			if ($clientId <= 0) throw new RuntimeException('Email tenant context is missing');
			// Commit the durable state before releasing the same lock used by the SMTP handoff.
			if (!$this->db instanceof PDO || $this->db->inTransaction()) throw new RuntimeException('Suppression changes require their own PDO transaction');
			$this->db->beginTransaction();
			$transaction = true;
			if ($active) {
				$this->query('INSERT INTO email_suppression (clientid, email, active, reason, suppressedat, suppressedby) VALUES (?, ?, 1, ?, NOW(), ?) ON DUPLICATE KEY UPDATE active = 1, reason = VALUES(reason), suppressedat = NOW(), suppressedby = VALUES(suppressedby), releasedat = NULL, releasedby = NULL, releasereason = NULL', [$clientId, $email, $reason, $actor]);
			} else {
				if (!$this->status($clientId, $email)) throw new RuntimeException('Email suppression does not exist');
				$this->query('UPDATE email_suppression SET active = 0, releasedat = NOW(), releasedby = ?, releasereason = ? WHERE clientid = ? AND email = ?', [$actor, $reason, $clientId, $email]);
			}
			$this->query('INSERT INTO email_suppression_event (clientid, email, action, reason, created, createdby) VALUES (?, ?, ?, ?, NOW(), ?)', [$clientId, $email, $active ? 'suppress' : 'release', $reason, $actor]);
			$this->query('UPDATE email SET suppressed = ?, suppressionreason = ?, suppresseddate = '.($active ? 'NOW()' : 'NULL').' WHERE clientid = ? AND '.self::sqlAddress('email').' = ?', [(int)$active, $active ? $reason : null, $clientId, $email]);
			$this->db->commit();
			$transaction = false;
		} finally {
			if ($transaction) $this->db->rollback();
			$this->unlock();
		}
	}

	// The reserved attempt of the author's draft that is being sent with this message (mail module, Mail_Service_Send).
	private function composed(int $clientId, int $messageId, int $author): bool
	{
		return $author > 0 && (bool)$this->query("SELECT s.id FROM mailsend s JOIN maildraft d ON d.clientid = s.clientid AND d.id = s.draftid AND d.userid = s.userid AND d.state = 'sending'"
			. " WHERE s.clientid = ? AND s.emailmessageid = ? AND s.userid = ? AND s.state = 'reserved' LIMIT 1", [$clientId, $messageId, $author]);
	}

	public function dispatch(int $clientId, int $messageId, array $envelope, string $subject, string $body, callable $send): array
	{
		$reason = 'message_lookup';
		try {
			$message = $this->query('SELECT * FROM emailmessage WHERE id = ? AND clientid = ? AND deleted = 0', [$messageId, $clientId])[0] ?? null;
			$reason = 'message_context';
			if (!$message || $messageId <= 0 || $clientId <= 0) throw new RuntimeException('Email message context is unavailable');
			$reason = 'sender_context';
			if (empty($message['senderclientid'])) throw new RuntimeException('Email sender tenant is missing');
			$reason = 'message_purpose';
			$purpose = $message['purpose'] ?? null;
			$campaign = !empty($message['campaignid']) || $message['module'] === 'campaigns';
			// Correspondence: one message a user wrote in the mail module, proven by its reserved attempt of the author's own
			// draft (Mail_Service_Send). A campaign context always wins; any contradiction blocks.
			$correspondence = $purpose === 'correspondence';
			if ($correspondence && ($campaign || $message['module'] !== 'mail' || $message['controller'] !== 'compose' || !$this->composed($clientId, $messageId, (int)$message['messagesentby'])))
				throw new RuntimeException('Conflicting email purpose');
			$marketing = $campaign || ($purpose !== 'transaction' && !$correspondence);
			if (!in_array($purpose, [null, 'marketing', 'transaction', 'correspondence'], true) || ($marketing && $purpose === 'transaction')) throw new RuntimeException('Conflicting email purpose');
			$reason = 'subject_mismatch';
			if ($subject !== $message['subject']) throw new RuntimeException('Email subject does not match its stored context');
			$reason = 'body_mismatch';
			if ($body !== $message['body']) throw new RuntimeException('Email body does not match its stored context');
			$reason = 'recipient_validation';
			// Each address must reach the field it is stored in (To, Cc, Bcc). An address repeated in a later field is sent
			// only once, in the first one (as PHPMailer does), so it is expected there only.
			$normalize = [self::class, $marketing || $correspondence ? 'normalize' : 'transactionAddress'];
			$fields = $seen = [];
			foreach (['to' => 'recipient', 'cc' => 'cc', 'bcc' => 'bcc'] as $field => $column) {
				$expected = array_values(array_diff(array_unique(array_map($normalize, array_filter(explode(',', (string)($message[$column] ?? '')), 'strlen'))), $seen));
				$actual = array_values(array_unique(array_map($normalize, $envelope[$field] ?? [])));
				sort($expected); sort($actual);
				$fields[] = [$expected, $actual];
				$seen = array_merge($seen, $expected);
			}
			$addresses = array_values(array_unique($seen));
			sort($addresses);
			$reason = 'envelope_mismatch';
			foreach ($fields as [$expected, $actual]) if ($actual !== $expected) throw new RuntimeException('Email envelope does not match its stored context');
			$reason = 'recipient_missing';
			if (!$addresses) throw new RuntimeException('Email recipient is missing');
			if ($marketing || $correspondence) {
				$reason = 'suppression_snapshot';
				$state = $this->query('SELECT @@autocommit AS auto')[0];
				if (!$this->db instanceof PDO || !$state['auto'] || $this->db->inTransaction()) throw new RuntimeException('Marketing handoff requires a current committed suppression state');
				$reason = 'marketing_scope';
				$sender = (int)($message['senderclientid'] ?? 0);
				$this->assertMarketingScope($sender, $clientId);
				$reason = 'suppression_lock';
				$this->lock($clientId, $addresses);
				$reason = 'suppression_schema';
				$this->ready();
				$reason = 'suppression_status';
				foreach ($addresses as $email) {
					if ($marketing && !empty($this->status($clientId, $email)['active'])) return ['sent' => false, 'blocked' => true, 'error' => 'MESSAGES_EMAIL_BLOCKED_SUPPRESSED'];
					// Correspondence passes a pure marketing suppression; bounces, complaints and unclear states still block.
					if ($correspondence && $this->correspondence($clientId, $email) === 'blocked') return ['sent' => false, 'blocked' => true, 'error' => 'MESSAGES_EMAIL_BLOCKED_DELIVERY'];
				}
			}
			$reason = 'transport_handoff';
			return $send();
		} catch (Throwable $exception) {
			// Never log database exception text: it may contain message content or addresses.
			error_log('Email protection blocked message '.(int)$messageId.': '.$reason.' ('.get_class($exception).')');
			$error = str_starts_with($reason, 'suppression_') ? 'MESSAGES_EMAIL_BLOCKED_SUPPRESSION_UNAVAILABLE' : 'MESSAGES_EMAIL_BLOCKED_CONTEXT';
			return ['sent' => false, 'blocked' => true, 'error' => $exception->getCode() === 1001 ? 'MESSAGES_EMAIL_BLOCKED_SHARED' : $error];
		} finally {
			$this->unlock();
		}
	}
}
