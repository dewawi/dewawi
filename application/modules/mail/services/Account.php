<?php

// Resolves the IMAP password of a mailbox. A stored sending password is only reused while the recorded
// authorization still describes exactly the same account and endpoint and the operator rules still allow it.
class Mail_Service_Account
{
	public const SOURCES = ['imap', 'user_smtp', 'client_smtp'];

	/** Current SMTP account of the source, read only: ['host', 'user', 'password'] or null. */
	public static function smtp(Zend_Db_Adapter_Abstract $db, array $mailbox, string $source): ?array
	{
		if ($source === 'user_smtp') {
			if ($mailbox['type'] !== 'personal' || empty($mailbox['owneruserid'])) return null;
			$row = $db->fetchRow('SELECT smtphost AS host, smtpuser AS user, smtppass AS password FROM user WHERE id = ? AND clientid = ? AND activated = 1 AND deleted = 0', [(int)$mailbox['owneruserid'], (int)$mailbox['clientid']]);
		} elseif ($source === 'client_smtp') {
			if ($mailbox['type'] !== 'shared') return null;
			$row = $db->fetchRow('SELECT smtphost AS host, smtpuser AS user, smtppass AS password FROM config WHERE clientid = ? ORDER BY id LIMIT 1', [(int)$mailbox['clientid']]);
		} else return null;
		if (!$row || trim((string)$row['host']) === '' || trim((string)$row['user']) === '' || (string)$row['password'] === '') return null;
		return ['host' => strtolower(trim((string)$row['host'])), 'user' => trim((string)$row['user']), 'password' => (string)$row['password']];
	}

	/** Whether $smtp may authenticate at the endpoint: same host or operator mapping, and the same account name. */
	public static function reusable(?array $smtp, string $host, int $port, string $security, string $user): bool
	{
		return $smtp !== null && strtolower($smtp['user']) === strtolower(trim($user)) && DEEC_Mail_NetworkPolicy::trusted($smtp['host'], $host, $port, $security);
	}

	// Everything except the password itself: a changed password of the same account stays authorized.
	public static function fingerprint(array $mailbox, string $source, array $smtp): string
	{
		return DEEC_Mail_Credentials::fingerprint(['client' => (int)$mailbox['clientid'], 'mailbox' => (int)$mailbox['id'], 'source' => $source, 'owner' => (int)($mailbox['owneruserid'] ?? 0),
			'account' => $smtp['user'], 'smtphost' => $smtp['host'], 'imaphost' => (string)$mailbox['imaphost'], 'port' => (int)$mailbox['imapport'],
			'security' => (string)$mailbox['imapsecurity'], 'imapuser' => (string)$mailbox['imapuser']]);
	}

	// Account parts for a password entered for this mailbox itself.
	public static function own(array $mailbox): array { return ['host' => '', 'user' => trim((string)$mailbox['imapuser'])]; }

	/** @throws DomainException with a status code: credential_missing, authorization_required */
	public static function password(Zend_Db_Adapter_Abstract $db, array $mailbox): string
	{
		$source = (string)$mailbox['credentialsource'];
		if ($source === 'imap') {
			if ((string)$mailbox['credential'] === '') throw new DomainException('credential_missing');
			// A stored mailbox password is bound to the endpoint it was entered for.
			if (empty($mailbox['authfingerprint']) || !hash_equals((string)$mailbox['authfingerprint'], self::fingerprint($mailbox, 'imap', self::own($mailbox)))) throw new DomainException('credential_missing');
			try { return DEEC_Mail_Credentials::decrypt((int)$mailbox['clientid'], (int)$mailbox['id'], (string)$mailbox['credential'], (int)$mailbox['credentialkey']); }
			catch (RuntimeException $exception) { throw new DomainException('credential_missing'); }
		}
		if (!in_array($source, self::SOURCES, true)) throw new DomainException('credential_missing');
		$smtp = self::smtp($db, $mailbox, $source);
		if (!$smtp || !self::reusable($smtp, (string)$mailbox['imaphost'], (int)$mailbox['imapport'], (string)$mailbox['imapsecurity'], (string)$mailbox['imapuser'])
			|| empty($mailbox['authfingerprint']) || !hash_equals((string)$mailbox['authfingerprint'], self::fingerprint($mailbox, $source, $smtp))) throw new DomainException('authorization_required');
		return $smtp['password'];
	}
}
