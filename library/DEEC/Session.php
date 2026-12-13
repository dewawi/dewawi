<?php

class DEEC_Session
{
	// Server-side limits of a login for the working day in an ERP: a session left unattended ends after half a
	// working day and every session after one long working day. "Stay logged in" bridges two weeks of absence
	// and asks for the password once a month.
	public const IDLE_SECONDS = 14400; // 4 hours
	public const ABSOLUTE_SECONDS = 43200; // 12 hours
	public const REMEMBER_IDLE_SECONDS = 1209600; // 14 days
	public const REMEMBER_SECONDS = 2592000; // 30 days
	public const REMEMBER_KEY = 'dewawi_remember';
	// Login time, last request and a fingerprint of the password hash of an authenticated session.
	public const AUTH_KEY = 'dewawi_auth';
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
			// Logins end by the limits in refresh(). Collection removes the files of sessions unused for 30 days, which
			// keeps guest data such as shop carts as long as before, also where php.ini disables it for its own path.
			'gc_maxlifetime' => self::REMEMBER_SECONDS,
			'gc_probability' => 1,
			'gc_divisor' => 1000,
			'cookie_lifetime' => 0,
			'cookie_httponly' => true,
			'cookie_secure' => true,
			'cookie_samesite' => 'Lax',
			'use_only_cookies' => true,
			// A cookie with an unknown session ID gets a new session instead of the ID it brought.
			'use_strict_mode' => true,
		]);
	}

	public static function login(bool $remember, ?string $passwordHash): void
	{
		Zend_Session::regenerateId();
		Zend_Session::namespaceUnset('RequestCsrf');
		Zend_Session::namespaceUnset('ClientSwitch');
		Zend_Session::namespaceUnset('SystemUpdates');
		Zend_Session::namespaceUnset('FileManager');
		Zend_Session::namespaceUnset('MediaManager');

		unset($_SESSION[self::LOGIN_TOKEN_KEY], $_SESSION[self::PASSWORD_CHANGE_KEY]);
		$_SESSION[self::REMEMBER_KEY] = $remember;
		$_SESSION[self::AUTH_KEY] = ['login' => time(), 'seen' => time(), 'password' => self::fingerprint($passwordHash)];

		if ($remember) {
			self::refreshCookie();
		}
	}

	/**
	 * Records a request of an authenticated session and renews a remembered cookie. Returns the message key instead
	 * when the session has ended: after its idle or absolute limit, or because the password was changed elsewhere.
	 * Sessions from before these limits count from their first request with them.
	 */
	public static function refresh(?string $passwordHash): ?string
	{
		$now = time();
		$remember = !empty($_SESSION[self::REMEMBER_KEY]);
		$state = $_SESSION[self::AUTH_KEY] ?? null;
		if (!is_array($state) || !is_int($state['login'] ?? null) || !is_int($state['seen'] ?? null) || !is_string($state['password'] ?? null)) {
			$state = ['login' => $now, 'seen' => $now, 'password' => self::fingerprint($passwordHash)];
			// Such a session replaces a default password just like a new login.
			foreach (DEEC_Password::DEFAULTS as $default) {
				if (DEEC_Password::verify($default, $passwordHash)['valid']) $_SESSION[self::PASSWORD_CHANGE_KEY] = true;
			}
		}
		if (!hash_equals($state['password'], self::fingerprint($passwordHash))) return 'USERS_SESSION_PASSWORD_CHANGED';
		if ($now - $state['seen'] > ($remember ? self::REMEMBER_IDLE_SECONDS : self::IDLE_SECONDS)
			|| $now - $state['login'] > ($remember ? self::REMEMBER_SECONDS : self::ABSOLUTE_SECONDS)) return 'USERS_SESSION_EXPIRED';

		$state['seen'] = $now;
		$_SESSION[self::AUTH_KEY] = $state;
		if ($remember) self::refreshCookie();
		return null;
	}

	/**
	 * Keeps the session that changed its own password under a new ID, with the CSRF token of its open pages. Every
	 * other session of the account ends with its next request.
	 */
	public static function passwordChanged(string $passwordHash): void
	{
		Zend_Session::regenerateId();
		$state = $_SESSION[self::AUTH_KEY] ?? null;
		$_SESSION[self::AUTH_KEY] = ['password' => self::fingerprint($passwordHash)] + (is_array($state) ? $state : []) + ['login' => time(), 'seen' => time()];
		$csrf = new Zend_Session_Namespace('RequestCsrf');
		if (is_array($csrf->scope)) $csrf->scope = array_replace($csrf->scope, [0 => Zend_Session::getId()]);
		if (!empty($_SESSION[self::REMEMBER_KEY])) self::refreshCookie();
	}

	public static function logout(): void
	{
		if (Zend_Registry::isRegistered('RequestCsrfToken')) Zend_Registry::getInstance()->offsetUnset('RequestCsrfToken');
		// Nothing of the session outlives the logout, and its previous ID cannot be used again.
		$_SESSION = [];
		if (Zend_Session::isStarted()) Zend_Session::regenerateId();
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

	// The session keeps a one-way fingerprint of the password hash, never the hash itself.
	private static function fingerprint(?string $passwordHash): string
	{
		return hash('sha256', (string)$passwordHash);
	}

	private static function refreshCookie(): void
	{
		$params = session_get_cookie_params();

		setcookie(
			session_name(),
			session_id(),
			[
				// The browser keeps the cookie no longer than the server accepts the session.
				'expires' => min($_SESSION[self::AUTH_KEY]['login'] + self::REMEMBER_SECONDS, time() + self::REMEMBER_IDLE_SECONDS),
				'path' => $params['path'],
				'domain' => $params['domain'],
				'secure' => true,
				'httponly' => true,
				'samesite' => 'Lax',
			]
		);
	}
}
