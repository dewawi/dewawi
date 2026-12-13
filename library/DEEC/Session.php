<?php

class DEEC_Session
{
	public const REMEMBER_SECONDS = 2592000; // 30 days
	public const REMEMBER_KEY = 'dewawi_remember';
	public const LOGIN_TOKEN_KEY = 'dewawi_login_token';
	// Set for a session logged in with a known default password, which may then only be replaced.
	public const PASSWORD_CHANGE_KEY = 'dewawi_password_change';

	public static function configure(): void
	{
		if (Zend_Session::isStarted()) {
			return;
		}

		Zend_Session::setOptions([
			'save_path' => BASE_PATH . '/session/',
			'gc_maxlifetime' => self::REMEMBER_SECONDS,
			'cookie_lifetime' => 0,
			'cookie_httponly' => true,
			'cookie_secure' => true,
			'cookie_samesite' => 'Lax',
			'use_only_cookies' => true,
		]);
	}

	public static function login(bool $remember): void
	{
		Zend_Session::regenerateId();
		Zend_Session::namespaceUnset('RequestCsrf');
		Zend_Session::namespaceUnset('ClientSwitch');
		Zend_Session::namespaceUnset('SystemUpdates');
		Zend_Session::namespaceUnset('FileManager');
		Zend_Session::namespaceUnset('MediaManager');

		unset($_SESSION[self::LOGIN_TOKEN_KEY]);
		$_SESSION[self::REMEMBER_KEY] = $remember;

		if ($remember) {
			self::refreshCookie();
		}
	}

	public static function refresh(): void
	{
		if (empty($_SESSION[self::REMEMBER_KEY])) {
			return;
		}

		self::refreshCookie();
	}

	public static function logout(): void
	{
		unset($_SESSION[self::REMEMBER_KEY]);
		if (Zend_Registry::isRegistered('RequestCsrfToken')) Zend_Registry::getInstance()->offsetUnset('RequestCsrfToken');
		Zend_Session::namespaceUnset('RequestCsrf');
		Zend_Session::namespaceUnset('SystemUpdates');
		Zend_Session::namespaceUnset('ClientSwitch');
		Zend_Session::namespaceUnset('FileManager');
		Zend_Session::namespaceUnset('MediaManager');
	}

	/**
	 * Binds the login form to the guest session that displayed it, so that a login cannot be submitted from
	 * another site. The token outlives failed attempts and is replaced with the session at login.
	 */
	public static function loginToken(): string
	{
		Zend_Session::start();
		if (!is_string($_SESSION[self::LOGIN_TOKEN_KEY] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $_SESSION[self::LOGIN_TOKEN_KEY])) {
			$_SESSION[self::LOGIN_TOKEN_KEY] = bin2hex(random_bytes(32));
		}
		return $_SESSION[self::LOGIN_TOKEN_KEY];
	}

	public static function validLoginToken($token): bool
	{
		Zend_Session::start();
		$expected = $_SESSION[self::LOGIN_TOKEN_KEY] ?? null;
		return is_string($expected) && is_string($token) && strlen($token) === 64 && hash_equals($expected, $token);
	}

	public static function csrfToken(): string
	{
		$identity = (array)Zend_Auth::getInstance()->getIdentity();
		if (empty($identity['id']) || empty($identity['clientid'])) throw new RuntimeException('Authenticated CSRF context required');
		$scope = [Zend_Session::getId(), (int)$identity['id'], (int)$identity['clientid']];
		$session = new Zend_Session_Namespace('RequestCsrf');
		if ($session->scope !== $scope || !is_string($session->token) || !preg_match('/^[a-f0-9]{64}$/D', $session->token)) {
			$session->scope = $scope;
			$session->token = bin2hex(random_bytes(32));
		}
		return $session->token;
	}

	public static function validCsrfToken($token): bool
	{
		return Zend_Auth::getInstance()->hasIdentity() && is_string($token) && strlen($token) === 64 && hash_equals(self::csrfToken(), $token);
	}

	public static function csrfField(): string
	{
		if (!Zend_Registry::isRegistered('RequestCsrfToken')) return '';
		return '<input type="hidden" name="_csrf" value="'.htmlspecialchars(Zend_Registry::get('RequestCsrfToken'), ENT_QUOTES, 'UTF-8').'" data-autosave="false">';
	}

	private static function refreshCookie(): void
	{
		$params = session_get_cookie_params();

		setcookie(
			session_name(),
			session_id(),
			[
				'expires' => time() + self::REMEMBER_SECONDS,
				'path' => $params['path'],
				'domain' => $params['domain'],
				'secure' => true,
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);
	}
}
