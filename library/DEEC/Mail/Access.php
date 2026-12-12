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
