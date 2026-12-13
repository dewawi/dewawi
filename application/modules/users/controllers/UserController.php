<?php

class Users_UserController extends Zend_Controller_Action
{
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
							echo Zend_Json::encode(['saved' => true, 'fields' => DEEC_Mail_Smtp::saveFields(DEEC_Mail_Smtp::state('user', $userDb->getUser($id)), 'USERS_', [$this->view, 'translate'])]);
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
					DEEC_Mail_Smtp::prepareForm($form, DEEC_Mail_Smtp::state('user', $user));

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
				if(isset($data['passwordactual']) && $data['passwordactual']) {
					if(isset($data['passwordnew']) && $data['passwordnew']) {
						if(isset($data['passwordconfirm']) && $data['passwordconfirm']) {
							if($data['passwordnew'] == $data['passwordconfirm']) {
								if(password_verify($data['passwordactual'], $user['password'])) {
									if ($this->_helper->Access->isLocked($user['locked'], $user['lockedtime'], $this->_user['id'])) {
										echo Zend_Json::encode(['saved' => false, 'message' => 'locked']);
										return;
									}
									$lock = $this->_helper->Access->lock($id, $this->_user['id'], $user['locked'], $user['lockedtime']);
									if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
									$userDb->updateUser($id, array('password' => password_hash($data['passwordnew'], PASSWORD_DEFAULT)));
									echo Zend_Json::encode(array('saved' => true));
								} else {
									echo Zend_Json::encode(array('message' => $this->view->translate('MESSAGES_FORM_IS_INVALID')));
								}
							} else {
								echo Zend_Json::encode(array('message' => $this->view->translate('MESSAGES_FORM_IS_INVALID')));
							}
						} else {
							echo Zend_Json::encode(array('message' => $this->view->translate('MESSAGES_FORM_IS_INVALID')));
						}
					} else {
						echo Zend_Json::encode(array('message' => $this->view->translate('MESSAGES_FORM_IS_INVALID')));
					}
				} else {
					echo Zend_Json::encode(array('message' => $this->view->translate('MESSAGES_FORM_IS_INVALID')));
				}
			} else {
				$lock = $this->_helper->Access->lock($id, $this->_user['id'], $user['locked'], $user['lockedtime']);
				if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);
				if($id > 0) {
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

	public function loginAction()
	{
		$auth = Zend_Auth::getInstance();
		if($auth->hasIdentity()) $this->_helper->redirector->gotoSimple('index', 'index', 'index');

		$this->_helper->getHelper('layout')->disableLayout();

		$form = new Users_Form_Login();
		$this->view->form = $form;

		if($this->getRequest()->isPost()) {
			$formData = $this->getRequest()->getPost();
			if($form->isValid($formData)) {
				$username = $formData['username'];
				$password = $formData['password'];
				$stayLoggedIn = !empty($formData['stayLoggedIn']) ? 1 : 0;

				$userDb = new Users_Model_DbTable_User();
				try {
					if (filter_var($username, FILTER_VALIDATE_EMAIL)) {
						$user = $userDb->getUserByEmail($username);
					} else {
						$user = $userDb->getUserByUsername($username);
					}
				} catch (Exception $e) {
					$user = null;
				}

				if($user) {
					if($user->deleted) {
						$auth->clearIdentity();
						$this->_flashMessenger->addMessage('USERS_LOGIN_FAILED');
					} else {
						if($user->activated) {
							if(password_verify($password, $user->password)) {
								$rehash = password_needs_rehash($user->password, PASSWORD_DEFAULT);
								$login = true;
							} elseif($user->password == md5($password)) {
								$rehash = true;
								$login = true;
							} else {
								$rehash = false;
								$login = false;
								$auth->clearIdentity();
								$this->_flashMessenger->addMessage('USERS_LOGIN_FAILED');
							}

							if($rehash) {
								$userDb->updateUser($user->id, array('password' => password_hash($password, PASSWORD_DEFAULT)), $user->id);
							}

							if($login) {
								$storage = $auth->getStorage();
								$storage->write((object)array_diff_key($user->toArray(), array_flip(DEEC_Mail_Smtp::SECRETS)));

								DEEC_Session::login(
									(bool)$stayLoggedIn
								);

								$userDb->updateLoginTime($user->id);

								$target = $this->_getParam('url', null);

								$userTrackingDb = new Users_Model_DbTable_Usertracking();
								$userTrackingDb->addUsertracking($user, $target);

								if($target) {
									$url = explode('|', $target);

									if(isset($url[3]) && $url[3]) {
										$this->_helper->redirector->gotoSimple($url[2], $url[1], $url[0], ['id' => $url[3]]);
									} else {
										$this->_helper->redirector->gotoSimple($url[2], $url[1], $url[0]);
									}
								}

								$this->_helper->redirector->gotoSimple('index', 'index', 'index');
							}
						} else {
							$auth->clearIdentity();
							$this->_flashMessenger->addMessage('USERS_LOGIN_FAILED');
						}
					}
				} else {
					$auth->clearIdentity();
					$this->_flashMessenger->addMessage('USERS_LOGIN_FAILED');
					$form->setValues($formData);
				}
			} else {
				$auth->clearIdentity();
				$this->_flashMessenger->addMessage('USERS_LOGIN_FAILED');
				$form->setValues($formData);
			}

		}
		$this->view->messages = array_merge(
						$this->_flashMessenger->getMessages(),
						$this->_flashMessenger->getCurrentMessages()
						);
		$this->_flashMessenger->clearCurrentMessages();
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
