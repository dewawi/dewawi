<?php

// Mailbox access context shared by the mail module and the global navigation.
final class DEEC_Mail_Access
{
	/** @return array{0: int, 1: int}|null selected tenant and authenticated user */
	public static function context(): ?array
	{
		$user = Zend_Registry::isRegistered('User') ? Zend_Registry::get('User') : [];
		$client = Zend_Registry::isRegistered('Client') ? Zend_Registry::get('Client') : [];
		if (!Zend_Auth::getInstance()->hasIdentity() || empty($user['id']) || empty($user['clientid']) || (int)$user['clientid'] !== (int)($client['id'] ?? 0)) return null;
		return [(int)$user['clientid'], (int)$user['id']];
	}

	// The selected tenant is the account's own tenant (not one reached through tenant switching).
	public static function home(): bool
	{
		$context = self::context();
		$db = Zend_Db_Table::getDefaultAdapter();
		return $context && $db && (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ? AND activated = 1 AND deleted = 0', [$context[1]]) === $context[0];
	}

	// Members read; users with the setup permission and tenant administrators of their own tenant set up mailboxes;
	// users with the send permission and an SMTP account in their profile write (Mail_Service_Compose).
	public static function visible(DEEC_Permission $permission): bool
	{
		if (self::hasMailbox()) return true;
		$user = Zend_Registry::get('User');
		return (!empty($user['admin']) || $permission->hasPermission('mail', 'mailbox', 'add') || self::writer($permission)) && self::home();
	}

	// The cheap navigation check of the personal sender; the compose pages check the account completely.
	private static function writer(DEEC_Permission $permission): bool
	{
		$context = self::context();
		$db = Zend_Db_Table::getDefaultAdapter();
		return $context && $db && $permission->hasActionPermission('contacts', 'contact', 'send')
			&& (bool)$db->fetchOne("SELECT 1 FROM user WHERE id = ? AND clientid = ? AND TRIM(COALESCE(smtphost, '')) <> '' AND TRIM(COALESCE(smtpuser, '')) <> ''", [$context[1], $context[0]]);
	}

	public static function hasMailbox(): bool
	{
		$context = self::context();
		$db = Zend_Db_Table::getDefaultAdapter();
		if (!$context || !$db) return false;
		try {
			return (bool)$db->fetchOne('SELECT 1 FROM mailboxuser mu JOIN mailbox m ON m.clientid = mu.clientid AND m.id = mu.mailboxid AND m.deleted = 0 WHERE mu.clientid = ? AND mu.userid = ? LIMIT 1', $context);
		} catch (Zend_Db_Exception $exception) {
			// The navigation entry stays hidden until migration 007 has been applied.
			return false;
		}
	}
}
