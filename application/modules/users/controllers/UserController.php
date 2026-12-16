<?php

class Users_UserController extends Zend_Controller_Action
{
	// Confirmation an operator stores on the server before a known default password may be replaced (see operatorConfirmed()).
	public const OPERATOR_FILE = '/configs/password-change.txt';
	private const OPERATOR_CODE_KEY = 'dewawi_operator_code';

	protected $_date = null;

	protected $_user = null;

	/**
	 * FlashMessenger
	 *
	 * @var Zend_Controller_Action_Helper_FlashMessenger
	 */
	protected $_flashMessenger = null;

	public function init()
	{
		$params = $this->_getAllParams();

		$this->_date = date('Y-m-d H:i:s');

		$this->view->id = isset($params['id']) ? $params['id'] : 0;
		$this->view->action = $params['action'];
		$this->view->controller = $params['controller'];
		$this->view->module = $params['module'];
		if(Zend_Registry::isRegistered('User')) {
			$this->view->user = $this->_user = Zend_Registry::get('User');
			$this->view->mainmenu = $this->_helper->MainMenu->getMainMenu();
		}
		$this->_flashMessenger = $this->_helper->getHelper('FlashMessenger');
	}

	public function editAction()
	{
		$id = $this->_user['id'];
		$request = $this->getRequest();
		$activeTab = $request->getCookie('tab', null);

		$userDb = new Users_Model_DbTable_User();
		$user = $userDb->getUser($id);

		if(false) {
			$this->_helper->redirector->gotoSimple('view', 'user', null, array('id' => $id));
		} else {
			$form = new Users_Form_User();
			$options = $this->_helper->Options->getOptions($form);

			if($request->isPost()) {
				$this->_helper->viewRenderer->setNoRender();
				$this->_helper->getHelper('layout')->disableLayout();

				$data = (array)$request->getPost();
				$element = (string)key($data);

				if (isset($data['password']) && $data['password'] === 'xxxxxxxxxx') {
					unset($data['password']);
				}

				// Pages rendered before encrypted storage showed this placeholder; it is never stored as a password.
				if (isset($data['smtppass']) && $data['smtppass'] === 'xxxxxxxxxx') {
					unset($data['smtppass']);
				}

				$allowedFields = array_flip([
					'name', 'email', 'emailsender', 'smtphost', 'smtpuser', 'smtppass', 'smtppassremove',
				]);

				if (array_diff_key($data, $allowedFields)) {
					$this->getResponse()->setHttpResponseCode(403);
					echo Zend_Json::encode(['saved' => false, 'message' => 'Access denied']);
					return;
				}

				foreach ($data as $value) {
					if (!is_string($value)) {
						$this->getResponse()->setHttpResponseCode(400);
						echo Zend_Json::encode(['saved' => false, 'message' => 'Form is invalid']);
						return;
					}
				}

				if ($form->getElement($element) && $form->isValidPartial($data)) {
					$values = $form->getFilteredValuesPartial($data);
					if ($values) {
						if ($this->_helper->Access->isLocked($user['locked'], $user['lockedtime'], $this->_user['id'])) {
							echo Zend_Json::encode(['saved' => false, 'message' => 'locked']);
							return;
						}
						$lock = $this->_helper->Access->lock($id, $this->_user['id'], $user['locked'], $user['lockedtime']);
						if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
						try {
							$values = DEEC_Mail_Smtp::values($userDb->getAdapter(), 'user', $user, $values);
						} catch (DomainException $exception) {
							echo Zend_Json::encode(['saved' => false, 'message' => $exception->getMessage()]);
							return;
						}
						if ($values) $userDb->updateUser($id, $values);
						// The password field empties and shows the state for the saved server and account.
						if (array_intersect_key($values, array_flip(['smtphost', 'smtpuser', 'smtpcredential', 'smtppass']))) {
							echo Zend_Json::encode(['saved' => true, 'fields' => DEEC_Mail_Smtp::saveFields(DEEC_Mail_Smtp::formState('user', $userDb->getUser($id)), 'USERS_', [$this->view, 'translate'])]);
							return;
						}
					}
					echo Zend_Json::encode(['saved' => true]);
				} else {
					echo Zend_Json::encode([
						'saved' => false,
						'message' => 'Form is invalid',
						'errors' => $form->getErrors(),
					]);
				}
				return;
			} else {
				$lock = $this->_helper->Access->lock($id, $this->_user['id'], $user['locked'], $user['lockedtime']);
				if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
				if($id > 0) {
					$form->setValues(array_diff_key($user, array_flip(DEEC_Mail_Smtp::SECRETS)));
					$form->setValue('password', 'xxxxxxxxxx');
					DEEC_Mail_Smtp::prepareForm($form, DEEC_Mail_Smtp::formState('user', $user));

					$this->view->form = $form;
					$this->view->activeTab = $activeTab;
				}
			}
		}
		$this->view->messages = array_merge(
			$this->_helper->flashMessenger->getMessages(),
			$this->_helper->flashMessenger->getCurrentMessages()
		);
		$this->_helper->flashMessenger->clearCurrentMessages();
	}

	public function passwordAction()
	{
		$this->_helper->getHelper('layout')->setLayout('plain');

		$id = $this->_user['id'];
		$request = $this->getRequest();
		$activeTab = $request->getCookie('tab', null);

		$userDb = new Users_Model_DbTable_User();
		$user = $userDb->getUser($id);

		if(false) {
			$this->_helper->redirector->gotoSimple('view', 'user', null, array('id' => $id));
		} else {
			$form = new Users_Form_Password();
			$options = $this->_helper->Options->getOptions($form);

			if($request->isPost()) {
				$this->_helper->viewRenderer->setNoRender();
				$this->_helper->getHelper('layout')->disableLayout();
				$data = $request->getPost();
				foreach (['passwordactual', 'passwordnew', 'passwordconfirm'] as $field) {
					if (isset($data[$field]) && !is_string($data[$field])) {
						$this->getResponse()->setHttpResponseCode(400);
						echo Zend_Json::encode(['saved' => false, 'message' => 'Form is invalid']);
						return;
					}
				}
				$actual = (string)($data['passwordactual'] ?? '');
				$new = (string)($data['passwordnew'] ?? '');
				if($actual === '' || $new === '' || $new !== (string)($data['passwordconfirm'] ?? '')) {
					echo Zend_Json::encode(array('message' => $this->view->translate('MESSAGES_FORM_IS_INVALID')));
					return;
				}
				$error = DEEC_Password::policyError($new, [$user['username'], $user['email'], $user['name']]);
				if($error) {
					echo Zend_Json::encode(['saved' => false, 'message' => $error]);
					return;
				}
				$default = !empty($_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY]);
				if($default && !$this->operatorConfirmed()) {
					echo Zend_Json::encode(['saved' => false, 'message' => 'MESSAGES_PASSWORD_OPERATOR_REQUIRED']);
					return;
				}
				// Checking the current password is limited like a login, also for a session used by someone else.
				$address = (string)$request->getServer('REMOTE_ADDR');
				$throttle = new DEEC_LoginThrottle();
				try {
					$wait = $throttle->attempt('user:' . $id, $address)['wait'];
				} catch(RuntimeException $exception) {
					$this->logThrottleUnavailable($exception);
					echo Zend_Json::encode(['saved' => false, 'message' => 'MESSAGES_SAVE_FAILED']);
					return;
				}
				if($wait > 0) {
					echo Zend_Json::encode(['saved' => false, 'message' => 'MESSAGES_PASSWORD_LIMITED']);
					return;
				}
				if(!DEEC_Password::verify($actual, $user['password'])['valid']) {
					echo Zend_Json::encode(['saved' => false, 'message' => 'MESSAGES_PASSWORD_ACTUAL_INVALID']);
					return;
				}
				$this->throttleSuccess($throttle, 'user:' . $id, $address);
				if ($this->_helper->Access->isLocked($user['locked'], $user['lockedtime'], $this->_user['id'])) {
					echo Zend_Json::encode(['saved' => false, 'message' => 'locked']);
					return;
				}
				$lock = $this->_helper->Access->lock($id, $this->_user['id'], $user['locked'], $user['lockedtime']);
				if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
				// The change applies only to the password that was just confirmed, not to one changed elsewhere meanwhile.
				$hash = DEEC_Password::hash($new);
				if(!$userDb->replacePassword((int)$id, $user['password'], $hash, (int)$id)) {
					echo Zend_Json::encode(['saved' => false, 'message' => 'MESSAGES_SAVE_FAILED']);
					return;
				}
				DEEC_Session::passwordChanged($hash);
				if($default) {
					unset($_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY], $_SESSION[self::OPERATOR_CODE_KEY]);
					// The confirmation is used up; it is removed where the web server may delete it.
					@unlink(BASE_PATH . self::OPERATOR_FILE);
					error_log(sprintf('DEWAWI security: default password of user %d replaced after confirmation by the operator', (int)$id));
				}
				echo Zend_Json::encode(array('saved' => true));
			} else {
				$lock = $this->_helper->Access->lock($id, $this->_user['id'], $user['locked'], $user['lockedtime']);
				if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
				if($id > 0) {
					$this->view->form = $form;
					$this->view->activeTab = $activeTab;
					if(!empty($_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY])) {
						$this->view->operatorFile = ltrim(self::OPERATOR_FILE, '/');
						$this->view->operatorCode = $this->operatorCode();
					}
				}
			}
		}
		$this->view->messages = array_merge(
			$this->_helper->flashMessenger->getMessages(),
			$this->_helper->flashMessenger->getCurrentMessages(),
			empty($_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY]) ? [] : [['type' => 'warning', 'message' => 'USERS_PASSWORD_DEFAULT']]
		);
		$this->_helper->flashMessenger->clearCurrentMessages();
	}

	public function loginAction()
	{
		$auth = Zend_Auth::getInstance();
		if($auth->hasIdentity()) $this->_helper->redirector->gotoSimple('index', 'index', 'index');

		$this->_helper->getHelper('layout')->disableLayout();

		$request = $this->getRequest();
		$form = new Users_Form_Login();
		$this->view->form = $form;

		if($request->isPost()) {
			$data = (array)$request->getPost();
			$login = is_string($data['username'] ?? null) ? $data['username'] : '';
			$password = is_string($data['password'] ?? null) ? $data['password'] : '';
			$remember = !empty($data['stayLoggedIn']);
			// The password is never rendered back into the page.
			$form->setValues(['username' => $login, 'stayLoggedIn' => $remember ? 1 : 0]);

			if(!DEEC_Session::validLoginToken($data['_csrf'] ?? null)) {
				// The page was open longer than its session, or the form was submitted from another site.
				$this->_flashMessenger->addMessage(['type' => 'warning', 'message' => 'USERS_LOGIN_PAGE_EXPIRED']);
			} elseif($login === '' || $password === '') {
				$this->_flashMessenger->addMessage('USERS_LOGIN_FAILED');
			} else {
				$message = $this->authenticate($login, $password, $remember);
				if($message) $this->_flashMessenger->addMessage($message);
			}
		}

		$this->view->loginToken = DEEC_Session::loginToken();
		$this->view->messages = array_merge(
						$this->_flashMessenger->getMessages(),
						$this->_flashMessenger->getCurrentMessages()
						);
		$this->_flashMessenger->clearCurrentMessages();
	}

	/**
	 * Logs the user in and redirects, or returns the message to show. Unknown, deleted and deactivated accounts
	 * fail like a wrong password, with the same message and the same password hashing work.
	 */
	private function authenticate(string $login, #[\SensitiveParameter] string $password, bool $remember)
	{
		$userDb = new Users_Model_DbTable_User();
		try {
			$row = filter_var($login, FILTER_VALIDATE_EMAIL) ? $userDb->getUserByEmail($login) : $userDb->getUserByUsername($login);
		} catch (Exception $e) {
			$row = null;
		}
		$user = $row ? $row->toArray() : null;
		$address = (string)$this->getRequest()->getServer('REMOTE_ADDR');
		$account = $user ? 'user:' . $user['id'] : 'login:' . $login;
		$throttle = new DEEC_LoginThrottle();

		try {
			$attempt = $throttle->attempt($account, $address);
		} catch(RuntimeException $exception) {
			// Without the failure counters no password is checked; the cause is in the server log.
			$this->logThrottleUnavailable($exception);
			$this->getResponse()->setHttpResponseCode(503);
			return ['type' => 'danger', 'message' => 'USERS_LOGIN_UNAVAILABLE'];
		}
		if($attempt['wait'] > 0) {
			if($attempt['notice']) $this->logLogin('limited', $user, $address);
			$this->getResponse()->setHttpResponseCode(429)->setHeader('Retry-After', (string)$attempt['wait'], true);
			$minutes = (int)ceil($attempt['wait'] / 60);
			return ['type' => 'warning', 'message' => $minutes === 1
				? $this->view->translate('USERS_LOGIN_LIMITED_MINUTE')
				: sprintf($this->view->translate('USERS_LOGIN_LIMITED'), $minutes)];
		}

		$check = DEEC_Password::verify($password, $user['password'] ?? null);
		$valid = $check['valid'] && !empty($user['activated']);
		if($valid && $check['rehash']) {
			$hash = DEEC_Password::hash($password);
			// A password changed in the meantime is kept; the login then fails like any outdated password.
			if($userDb->replacePassword((int)$user['id'], $user['password'], $hash)) $user['password'] = $hash;
			else $valid = false;
		}
		if(!$valid) {
			$this->logLogin('failed', $user, $address);
			return 'USERS_LOGIN_FAILED';
		}
		$this->throttleSuccess($throttle, $account, $address);

		Zend_Auth::getInstance()->getStorage()->write((object)['id' => (int)$user['id'], 'clientid' => (int)$user['clientid']]);
		DEEC_Session::login($remember, $user['password']);
		$userDb->updateLoginTime($user['id']);

		$target = $this->loginTarget($this->_getParam('url', null));
		$userTrackingDb = new Users_Model_DbTable_Usertracking();
		$userTrackingDb->addUsertracking((object)$user, $target ? implode('|', $target) : null);

		if(DEEC_Password::isDefault($password)) {
			$_SESSION[DEEC_Session::PASSWORD_CHANGE_KEY] = true;
			$this->_helper->redirector->gotoSimple('password', 'user', 'users');
		}
		if($target) {
			$this->_helper->redirector->gotoSimple($target[2], $target[1], $target[0], isset($target[3]) ? ['id' => $target[3]] : []);
		}
		$this->_helper->redirector->gotoSimple('index', 'index', 'index');
	}

	/**
	 * Returns the page the login was requested for as [module, controller, action, id], in the route spelling the
	 * application dispatches. Anything else, and the login pages themselves, lead to the start page.
	 */
	private function loginTarget($value): ?array
	{
		if(!is_string($value) || $value === '') return null;
		$parts = explode('|', $value);
		if(count($parts) < 3 || count($parts) > 4) return null;
		foreach(array_slice($parts, 0, 3) as $part) {
			if(!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $part)) return null;
		}
		if(isset($parts[3]) && !preg_match('/^[1-9][0-9]{0,9}$/D', $parts[3])) return null;
		if($parts[0] === 'users' && $parts[1] === 'user' && in_array($parts[2], ['login', 'logout', 'session'], true)) return null;
		return $parts;
	}

	// A login that succeeded is not refused because its attempt could not be taken back; it then simply stays counted.
	private function throttleSuccess(DEEC_LoginThrottle $throttle, string $account, string $address): void
	{
		try { $throttle->success($account, $address); }
		catch(RuntimeException $exception) { $this->logThrottleUnavailable($exception); }
	}

	private function logThrottleUnavailable(RuntimeException $exception): void
	{
		error_log('DEWAWI security: login attempts cannot be counted, logins are refused (' . $exception->getMessage() . '); cache/login-rate must be writable for the web server');
	}

	/**
	 * The code that confirms the replacement of a known default password in this session. Whoever only knows the
	 * default password cannot store it on the server, so the account cannot be taken over that way.
	 */
	private function operatorCode(): string
	{
		$code = $_SESSION[self::OPERATOR_CODE_KEY] ?? null;
		if(!is_string($code) || !preg_match('/^[A-F0-9]{4}-[A-F0-9]{4}-[A-F0-9]{4}$/D', $code)) {
			$code = $_SESSION[self::OPERATOR_CODE_KEY] = implode('-', str_split(strtoupper(bin2hex(random_bytes(6))), 4));
		}
		return $code;
	}

	// Whether the operator stored the code of this session in OPERATOR_FILE; case, spaces and dashes do not matter.
	private function operatorConfirmed(): bool
	{
		$code = $_SESSION[self::OPERATOR_CODE_KEY] ?? null;
		$path = BASE_PATH . self::OPERATOR_FILE;
		clearstatcache(true, $path);
		if(!is_string($code) || is_link($path) || !is_file($path) || filesize($path) > 256) return false;
		$content = @file_get_contents($path);
		$normalize = static fn(string $value): string => strtoupper(preg_replace('/[\s-]+/', '', $value));
		return is_string($content) && hash_equals($normalize($code), $normalize($content));
	}

	private function logLogin(string $event, ?array $user, string $address): void
	{
		// Only the account id and the address are logged, never the entered login name or password.
		error_log(sprintf('DEWAWI security: login %s for %s from %s', $event, $user ? 'user ' . (int)$user['id'] : 'an unknown account',
			filter_var($address, FILTER_VALIDATE_IP) ? $address : 'an unknown address'));
	}

	public function logoutAction()
	{
		DEEC_Session::logout();

		Zend_Auth::getInstance()->clearIdentity();

		$this->_helper->redirector->gotoSimple('index', 'index', 'index');
	}

	public function sessionAction(): void
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();

		$this->getResponse()
			->setHttpResponseCode(401)
			->setHeader(
				'Content-Type',
				'application/json; charset=UTF-8',
				true
			)
			->setBody(
				Zend_Json::encode([
					'ok' => false,
					'message' => 'session_expired',
				])
			);
	}

	public function clientAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();
		$this->getResponse()->setHeader('Cache-Control', 'no-store', true);
		$request = $this->getRequest();

		if(!Zend_Auth::getInstance()->hasIdentity()) {
			$this->getResponse()->setHttpResponseCode(401);
			return;
		}

		if(!$request->isPost()) {
			$this->getResponse()->setHeader('Allow', 'POST', true)->setHttpResponseCode(405);
			return;
		}

		$clientDb = new Application_Model_DbTable_Client();
		$form = new Application_Form_Client();
		$form->clientid->addMultiOptions($clientDb->getSwitchableClients());
		$data = $request->getPost();

		if(!is_scalar($data['clientid'] ?? null) || !$form->isValid($data)) {
			$this->getResponse()->setHttpResponseCode(403);
			return;
		}

		$authNamespace = new Zend_Session_Namespace('Zend_Auth');
		if ((int)$authNamespace->storage->clientid !== (int)$form->getValue('clientid')) {
			Zend_Session::namespaceUnset('FileManager');
			Zend_Session::namespaceUnset('MediaManager');
		}
		$authNamespace->storage->clientid = (int)$form->getValue('clientid');
	}

	public function languageAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();
		$value = $this->_getParam('language', '');
		$language = is_string($value) ? DEEC_Translate::normalizeLocale($value, '') : '';
		if ($language === '') {
			$this->getResponse()->setHttpResponseCode(400);
			return;
		}
		if($language) {
			$authNamespace = new Zend_Session_Namespace('Zend_Auth');
			$authNamespace->storage->language = $language;
		}
	}

	public function lockAction()
	{
		$id = $this->_getParam('id', 0);
		return $this->_helper->json($this->_helper->Access->lock($id, $this->_user['id']));
	}

	public function unlockAction()
	{
		$id = $this->_getParam('id', 0);
		return $this->_helper->json($this->_helper->Access->unlock($id));
	}

	public function keepaliveAction()
	{
		$id = $this->_getParam('id', 0);
		return $this->_helper->json($this->_helper->Access->keepalive($id));
	}

	public function validateAction()
	{
		$this->_helper->Validate();
	}
}
