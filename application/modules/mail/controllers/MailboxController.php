<?php

// Mailbox setup and status. Every change is a POST with the session CSRF token (Application_Plugin_Csrf).
class Mail_MailboxController extends Zend_Controller_Action
{
	private ?Mail_Service_Mailbox $mailboxes = null;

	public function init()
	{
		$this->view->assign(['module' => 'mail', 'controller' => 'mailbox', 'action' => $this->getRequest()->getActionName(), 'title' => $this->view->translate('MAIL_MAILBOXES'),
			'user' => Zend_Registry::get('User')]);
		$this->view->headLink()->appendStylesheet($this->view->baseUrl('/css/mail.css') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../css/mail.css'), 0, 12));
		$this->view->headScript()->appendFile($this->view->baseUrl('/js/mail.js') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../js/mail.js'), 0, 12));
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		try { $this->mailboxes = new Mail_Service_Mailbox(); } catch (RuntimeException $exception) { $this->mailboxes = null; }
	}

	// State changes are never accepted through GET, independent of the global CSRF route lists.
	private function post(): void
	{
		if (!$this->getRequest()->isPost()) throw new RuntimeException('MAIL_NOT_FOUND', 405);
	}

	private function service(): Mail_Service_Mailbox
	{
		if (!$this->mailboxes || !$this->mailboxes->available()) throw new RuntimeException('MAIL_DENIED', 403);
		return $this->mailboxes;
	}

	private function id(string $name = 'id'): int
	{
		$id = filter_var($this->_getParam($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		if ($id === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $id;
	}

	private function back(?int $id, string $notice): void
	{
		$params = ['module' => 'mail', 'controller' => 'mailbox', 'action' => $id ? 'view' : 'index'] + ($id ? ['id' => $id] : []) + ['notice' => $notice];
		$this->_helper->redirector->gotoUrl($this->view->url($params, 'default', true), ['prependBase' => false]);
	}

	public function indexAction()
	{
		try {
			$service = $this->service();
			$this->view->assign(['rows' => $service->overview(), 'createPersonal' => $service->canCreatePersonal(), 'admin' => $service->admin(), 'worker' => $this->worker(),
				'notice' => $this->notice(), 'zone' => $this->zone()]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	public function viewAction()
	{
		try {
			$service = $this->service();
			$id = $this->id();
			$mailbox = $service->find($id);
			$admin = $mailbox['type'] === 'shared' && $service->admin();
			$reason = (string)$this->_getParam('reason', '');
			$this->view->assign(['mailbox' => $mailbox, 'history' => $service->history($id), 'members' => $admin ? $service->members($id) : null, 'folders' => $service->folders($id),
				'sender' => $admin || ($mailbox['type'] === 'personal' && $mailbox['manage']) ? $service->sender($id) : null, 'self' => $service->userId(), 'worker' => $this->worker(), 'notice' => $this->notice(), 'zone' => $this->zone(),
				'reason' => in_array($reason, self::SENDER_ERRORS, true) ? $reason : null, 'ai' => $service->aiSetting($mailbox),
				// The AI checks of this mailbox in numbers, for its members only (Mail_Model_Inbox::aiStatus()), and on request
				// (statistics=1: they read every AI result of the mailbox) its statistics with only the user's own suggestions.
				'aiStatus' => ($inbox = new Mail_Model_Inbox())->aiStatus($id), 'aiStatistics' => false, 'aiStatisticsTimeout' => false]);
			if ($this->_getParam('statistics')) {
				try {
					$this->view->aiStatistics = $inbox->aiStatistics($id, Mail_Model_Inbox::statisticsUntil());
				} catch (DomainException $exception) {
					if ($exception->getMessage() !== 'MAIL_AI_STATISTICS_TIMEOUT') throw $exception;
					$this->view->aiStatisticsTimeout = true;
				}
			}
		} catch (Exception $exception) { $this->failure($exception); }
	}

	public function editAction()
	{
		try {
			$service = $this->service();
			$id = $this->_getParam('id') !== null ? $this->id() : null;
			// A further personal sender without IMAP mailbox: only its sending account.
			if (!$id && $this->_getParam('type') === 'sender') return $this->newSender([], null);
			if ($id) {
				$mailbox = $service->find($id);
				if (!in_array($mailbox['role'], ['owner', 'admin'], true) || ($mailbox['type'] === 'personal' && $mailbox['role'] !== 'owner')) throw new RuntimeException('MAIL_DENIED', 403);
				$form = $mailbox + ['reuse' => $mailbox['reuse'] && in_array($mailbox['credentialsource'], ['user_smtp', 'client_smtp'], true), 'reusable' => $mailbox['reuse']];
			} else {
				$form = $service->defaults($this->_getParam('type') === 'shared' ? 'shared' : 'personal');
				$form['reusable'] = $form['reuse'];
			}
			$this->view->assign(['form' => $form, 'id' => $id, 'error' => null]);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	public function saveAction()
	{
		$request = $this->getRequest();
		try { $this->post(); } catch (RuntimeException $exception) { return $this->failure($exception); }
		$id = $request->getPost('id') ? $this->id() : null;
		$input = array_intersect_key($request->getPost(), array_flip(['name', 'address', 'imaphost', 'imapport', 'imapsecurity', 'imapuser', 'reuse', 'password']));
		try {
			$service = $this->service();
			$type = $request->getPost('type') === 'shared' ? 'shared' : 'personal';
			// Refused before the server search as well, so overlong input never leads to a server contact.
			if (strlen((string)($input['password'] ?? '')) > DEEC_Mail_Credentials::MAX_PASSWORD) throw new DomainException('MAIL_SETUP_PASSWORD_TOO_LONG');
			if (trim((string)($input['imaphost'] ?? '')) === '') {
				// Without JavaScript the server is found while saving.
				$found = $service->discover($type, (string)($input['address'] ?? ''), microtime(true) + Mail_Service_Mailbox::TEST_BUDGET);
				if (!$found) throw new DomainException('MAIL_SETUP_NOT_FOUND');
				$input = array_merge($input, array_intersect_key($found, array_flip(['imaphost', 'imapport', 'imapsecurity'])), trim((string)($input['imapuser'] ?? '')) === '' ? ['imapuser' => $found['imapuser']] : []);
			}
			$result = $service->save($id, $type, $input, (string)$request->getServer('REMOTE_ADDR'));
			$this->back($result['id'], $result['tested'] ? 'connected' : 'saved');
		} catch (DomainException $exception) {
			// The form is shown again with the inputs; the password is never sent back.
			unset($input['password']);
			$this->getResponse()->setHttpResponseCode(422);
			$mailbox = $id ? $this->mailboxes->find($id) : $this->mailboxes->defaults($request->getPost('type') === 'shared' ? 'shared' : 'personal');
			$form = array_merge($mailbox, $input, ['reuse' => !empty($input['reuse']), 'reusable' => (bool)($mailbox['reuse'] ?? false)]);
			$this->view->assign(['form' => $form, 'id' => $id, 'error' => $exception->getMessage()]);
			$this->_helper->viewRenderer->setRender('edit');
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// JSON: endpoint suggestion for the form (TLS handshake and CAPABILITY only, no login).
	public function discoverAction()
	{
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		try {
			$this->post();
			$found = $this->service()->discover($this->getRequest()->getPost('type') === 'shared' ? 'shared' : 'personal', (string)$this->getRequest()->getPost('address'), microtime(true) + Mail_Service_Mailbox::TEST_BUDGET);
			$body = $found ?? ['found' => false];
		} catch (Exception $exception) {
			$this->getResponse()->setHttpResponseCode(DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, in_array($exception->getCode(), [403, 404], true) ? $exception->getCode() : 500));
			$body = ['found' => false];
		}
		$this->getResponse()->setHeader('Content-Type', 'application/json', true)->setBody(json_encode($body + ['found' => true], JSON_THROW_ON_ERROR));
	}

	public function syncAction() { $this->simple('request', 'requested'); }
	public function pauseAction() { $this->simple('pause', 'paused'); }
	public function resumeAction() { $this->simple('resume', 'resumed'); }
	public function retryAction() { $this->simple('retry', 'requested'); }

	private function simple(string $action, string $notice): void
	{
		try {
			$this->post();
			$id = $this->id();
			$this->service()->act($id, $action);
			$this->back($id, $notice);
		} catch (Exception $exception) { $this->failure($exception); }
	}

	public function confirmAction()
	{
		try {
			$this->post();
			$id = $this->id();
			$this->service()->confirm($id);
			$this->back($id, 'confirmed');
		} catch (DomainException $exception) { $this->back($id, 'password'); }
		catch (Exception $exception) { $this->failure($exception); }
	}

	public function removeAction()
	{
		try {
			$this->post();
			$id = $this->id();
			if ($this->getRequest()->getPost('confirm') !== '1') { $this->back($id, 'confirm'); return; }
			$this->service()->remove($id);
			$this->back(null, 'removed');
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// Retrieves a folder from now on (personal) or releases it to the members (shared), or stops that again.
	public function folderAction()
	{
		try {
			$this->post();
			$id = $this->id();
			$enable = $this->getRequest()->getPost('op') === 'enable';
			$this->service()->folder($id, $this->id('folder'), $enable);
			$this->back($id, $enable ? 'folder_on' : 'folder_off');
		} catch (Exception $exception) { $this->failure($exception); }
	}

	public function memberAction()
	{
		try {
			$this->post();
			$id = $this->id();
			// New members read only; the edit permission needs the explicit choice canwork=1. Unknown operations change nothing.
			// The send permission likewise needs canSend=1 or the separate operations send/nosend, the move permission canmove=1 or move/nomove.
			$op = $this->getRequest()->getPost('op', 'add');
			$confirm = $this->getRequest()->getPost('confirmself') === '1';
			if (!in_array($op, ['add', 'remove', 'work', 'read', 'send', 'nosend', 'move', 'nomove'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			if (in_array($op, ['work', 'read'], true)) $this->service()->permission($id, $this->id('user'), $op === 'work');
			elseif (in_array($op, ['send', 'nosend'], true)) $this->service()->sending($id, $this->id('user'), $op === 'send', $confirm);
			elseif (in_array($op, ['move', 'nomove'], true)) $this->service()->moving($id, $this->id('user'), $op === 'move');
			else $this->service()->member($id, $this->id('user'), $op !== 'remove', $confirm, $this->getRequest()->getPost('canwork') === '1', $this->getRequest()->getPost('cansend') === '1',
				$this->getRequest()->getPost('canmove') === '1');
			$this->back($id, 'members');
		} catch (DomainException $exception) { $this->back($id, in_array($exception->getMessage(), ['MAIL_MEMBER_SELF_CONFIRM', 'MAIL_MEMBER_SEND_SELF_CONFIRM'], true) ? 'self' : 'member'); }
		catch (Exception $exception) { $this->failure($exception); }
	}

	// Failures of the sender form that are shown on the mailbox page (no server text, no secrets).
	private const SENDER_ERRORS = ['MAIL_SENDER_INVALID', 'MAIL_SETUP_ADDRESS_INVALID', 'MAIL_SETUP_NAME_INVALID', 'MAIL_SENDER_SIGNATURE_TOO_LONG', 'MAIL_SENDER_ADDRESS_FOREIGN', 'MAIL_SENDER_CLIENT_MISSING',
		'MAIL_SETUP_KEY_MISSING', 'MAIL_SENDER_SERVER_INVALID', 'MAIL_SENDER_PASSWORD_REQUIRED', 'MAIL_SETUP_PASSWORD_TOO_LONG', 'MAIL_SETUP_RATE_LIMITED', 'MESSAGES_SMTP_SERVER_NOT_ALLOWED', 'MAIL_SENDER_TEST_FAILED'];

	// Sender of a mailbox (administrators of a shared, owners of a personal one) or, without id, a new personal sender
	// without IMAP mailbox: account and From address; tested before it is stored.
	public function senderAction()
	{
		try {
			$this->post();
			$input = $this->getRequest()->getPost();
			$remote = (string)$this->getRequest()->getServer('REMOTE_ADDR', '');
			if ($this->_getParam('id') === null) {
				try { $id = $this->service()->createSender($input, $remote); }
				catch (DomainException $exception) {
					$this->getResponse()->setHttpResponseCode(422);
					return $this->newSender($input, in_array($exception->getMessage(), self::SENDER_ERRORS, true) ? $exception->getMessage() : 'MAIL_SENDER_INVALID');
				}
				return $this->back($id, 'sender');
			}
			$id = $this->id();
			try { $this->service()->saveSender($id, $input, $remote); }
			catch (DomainException $exception) {
				$reason = in_array($exception->getMessage(), self::SENDER_ERRORS, true) ? $exception->getMessage() : 'MAIL_SENDER_INVALID';
				$this->_helper->redirector->gotoUrl($this->view->url(['module' => 'mail', 'controller' => 'mailbox', 'action' => 'view', 'id' => $id, 'notice' => 'sender_failed', 'reason' => $reason], 'default', true) . '#mail-sender',
					['prependBase' => false]);
				return;
			}
			$this->back($id, 'sender');
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// Form of a new personal sender; after a refusal with the inputs, never with the password.
	private function newSender(array $input, ?string $error): void
	{
		if (!$this->service()->canCreatePersonal()) throw new RuntimeException('MAIL_DENIED', 403);
		$text = fn(string $name, string $default = '') => is_string($input[$name] ?? null) ? $input[$name] : $default;
		$this->view->assign(['sender' => ['mode' => 'own', 'address' => $text('sendaddress'), 'name' => $text('sendername'), 'signature' => $text('sendsignature'), 'smtphost' => $text('smtphost'),
			'smtpport' => (int)$text('smtpport', '465') ?: 465, 'smtpsecure' => $text('smtpsecure', 'ssl'), 'smtpuser' => $text('smtpuser'), 'password' => 'none', 'problem' => null, 'shared' => false,
			'client' => null, 'conflicts' => []], 'error' => $error]);
		$this->_helper->viewRenderer->setRender('sender');
	}

	// Copy of sent messages in the Sent folder on the mail server.
	public function sentcopyAction()
	{
		try {
			$this->post();
			$id = $this->id();
			$enable = $this->getRequest()->getPost('sentcopy') === '1';
			$folder = (string)$this->getRequest()->getPost('folder', '');
			$this->service()->sentCopy($id, $enable, $enable && $folder !== '' ? $this->id('folder') : null);
			$this->back($id, $enable ? 'sentcopy_on' : 'sentcopy_off');
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// AI hints of a shared (administrators) or own personal mailbox (its owner): mode off, manual or auto; turning them on needs confirm=1.
	public function aiAction()
	{
		try {
			$this->post();
			$id = $this->id();
			$mode = (string)$this->getRequest()->getPost('aimode', '');
			$this->service()->ai($id, $mode, $this->getRequest()->getPost('confirm') === '1');
			$this->back($id, 'ai_' . $mode);
		} catch (DomainException $exception) { $this->back($id, $exception->getMessage() === 'MAIL_AI_UNAVAILABLE' ? 'ai_unavailable' : 'ai_confirm'); }
		catch (Exception $exception) { $this->failure($exception); }
	}

	// Replies prepared without a request (Mail_Service_Mailbox::reply()): who decides about the AI hints switches it on (reply=1) or off.
	public function replyAction()
	{
		try {
			$this->post();
			$id = $this->id();
			$on = $this->getRequest()->getPost('reply') === '1';
			$this->service()->reply($id, $on);
			$this->back($id, $on ? 'reply_on' : 'reply_off');
		} catch (DomainException $exception) { $this->back($id, 'reply_unavailable'); }
		catch (Exception $exception) { $this->failure($exception); }
	}

	private function worker(): array
	{
		return (new Mail_Model_Worker(Mail_Model_Database::adapter()))->banner($this->mailboxes && $this->mailboxes->admin());
	}

	private function notice(): ?string
	{
		$notice = (string)$this->_getParam('notice', '');
		return in_array($notice, ['connected', 'saved', 'requested', 'paused', 'resumed', 'confirmed', 'password', 'removed', 'confirm', 'members', 'member', 'self', 'folder_on', 'folder_off', 'sender', 'sender_failed', 'sentcopy_on', 'sentcopy_off',
			'ai_off', 'ai_manual', 'ai_auto', 'ai_confirm', 'ai_unavailable', 'reply_on', 'reply_off', 'reply_unavailable'], true) ? $notice : null;
	}

	private function zone(): DateTimeZone
	{
		$config = Zend_Registry::isRegistered('Config') ? Zend_Registry::get('Config') : [];
		try { return new DateTimeZone((string)($config['timezone'] ?? 'UTC')); } catch (Exception $exception) { return new DateTimeZone('UTC'); }
	}

	private function failure(Exception $exception): void
	{
		$code = DEEC_UpdateDatabase::unavailable($this->getResponse(), $exception, $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405], true) ? $exception->getCode() : 500);
		if ($code === 500) error_log('Mailbox management failed: ' . get_class($exception));
		$this->getResponse()->setHttpResponseCode($code);
		if ($code === 405) $this->getResponse()->setHeader('Allow', 'POST', true);
		$this->view->mailError = $this->view->translate([403 => 'MAIL_DENIED', 500 => 'MAIL_FAILED', 503 => 'ERROR_UPDATE_PENDING'][$code] ?? 'MAIL_NOT_FOUND');
		$this->_helper->viewRenderer->setRender('error');
	}
}
