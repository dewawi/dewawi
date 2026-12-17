<?php

// Mailbox access context shared by the mail module and the global navigation.
final class DEEC_Mail_Access
{
	/**
	 * Selected tenant and authenticated user, only while the selected tenant is the active account's own tenant (read now
	 * from the database): mail is used only there, never through tenant switching. Memberships are granted to users of
	 * the mailbox's tenant only; those an account keeps after a move to another tenant give no access.
	 * @return array{0: int, 1: int}|null
	 */
	public static function context(): ?array
	{
		$user = Zend_Registry::isRegistered('User') ? Zend_Registry::get('User') : [];
		$client = Zend_Registry::isRegistered('Client') ? Zend_Registry::get('Client') : [];
		if (!Zend_Auth::getInstance()->hasIdentity() || empty($user['id']) || empty($user['clientid']) || (int)$user['clientid'] !== (int)($client['id'] ?? 0)) return null;
		$db = Zend_Db_Table::getDefaultAdapter();
		if (!$db || (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ? AND activated = 1 AND deleted = 0', [(int)$user['id']]) !== (int)$user['clientid']) return null;
		return [(int)$user['clientid'], (int)$user['id']];
	}

	/**
	 * Runs $run with the access a user has in a request for tenant $clientId (identity, User and Client as Bootstrap sets
	 * them), for the worker, which has no session; the previous state is restored afterwards. Null when the account is
	 * inactive or may no longer select that tenant.
	 */
	public static function actAs(int $clientId, int $userId, callable $run)
	{
		$registry = Zend_Registry::getInstance();
		$saved = [];
		foreach (['User', 'Client'] as $key) $saved[$key] = $registry->offsetExists($key) ? $registry->offsetGet($key) : null;
		$auth = Zend_Auth::getInstance();
		$storage = $auth->getStorage();
		try {
			$account = (new Users_Model_DbTable_User())->getActiveUserById($userId);
			if (!$account) return null;
			Zend_Registry::set('User', ['clientid' => $clientId] + array_intersect_key($account, array_flip(['id', 'username', 'name', 'email', 'admin', 'activated', 'deleted'])));
			$clients = new Application_Model_DbTable_Client();
			if (!array_key_exists($clientId, $clients->getSwitchableClients())) return null;
			Zend_Registry::set('Client', Application_Model_DbTable_Client::modules($clients->getClient()));
			$auth->setStorage(new Zend_Auth_Storage_NonPersistent());
			$auth->getStorage()->write((object)['id' => $userId, 'clientid' => $clientId]);
			return $run();
		} finally {
			$auth->setStorage($storage);
			foreach ($saved as $key => $value) {
				if ($value !== null) Zend_Registry::set($key, $value);
				elseif ($registry->offsetExists($key)) $registry->offsetUnset($key);
			}
		}
	}

	// Members read; users with the setup permission and tenant administrators of their own tenant set up mailboxes;
	// users with the send permission and an SMTP account in their profile write (Mail_Service_Compose).
	public static function visible(DEEC_Permission $permission): bool
	{
		if (self::hasMailbox()) return true;
		$user = Zend_Registry::get('User');
		return (!empty($user['admin']) || $permission->hasPermission('mail', 'mailbox', 'add') || self::writer($permission)) && self::context();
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
