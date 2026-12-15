<?php

class Mail_IndexController extends Zend_Controller_Action
{
	private ?Mail_Model_Inbox $inbox = null;

	public function init()
	{
		$this->view->assign(['module' => 'mail', 'controller' => 'index', 'action' => $this->getRequest()->getActionName(), 'title' => $this->view->translate('MAIL_INBOX')]);
		$this->view->headLink()->appendStylesheet($this->view->baseUrl('/css/mail.css') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../css/mail.css'), 0, 12));
		$this->view->headScript()->appendFile($this->view->baseUrl('/js/mail.js') . '?v=' . substr(hash_file('sha256', APPLICATION_PATH . '/../js/mail.js'), 0, 12));
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		try { $this->inbox = new Mail_Model_Inbox(); } catch (RuntimeException $exception) { $this->inbox = null; }
		$this->view->self = (DEEC_Mail_Access::context() ?? [0, 0])[1];
	}

	private function id(string $name, bool $optional = false): ?int
	{
		$value = $this->_getParam($name);
		if ($optional && ($value === null || $value === '')) return null;
		$id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
		if ($id === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		return $id;
	}

	private function inbox(): Mail_Model_Inbox
	{
		if (!$this->inbox) throw new RuntimeException('MAIL_DENIED', 403);
		return $this->inbox;
	}

	public function indexAction()
	{
		try {
			[$mailboxId, $folder] = $this->place();
			$page = filter_var($this->_getParam('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
			$filter = Mail_Model_Inbox::filter($this->getRequest()->getParams());
			$mailboxes = $this->inbox()->mailboxes();
			$list = $this->inbox()->messages($mailboxId, $page, $filter, $this->zone(), $folder);
			$folders = $this->inbox()->folders($mailboxes);
			$this->view->assign(['mailboxes' => $mailboxes, 'mailboxId' => $mailboxId, 'folder' => $folder, 'folders' => $folders, 'filter' => $filter, 'list' => $list, 'zone' => $this->zone(),
				'notice' => $this->notice()] + $this->status($mailboxes));
		} catch (Exception $exception) { $this->failure($exception); }
	}

	// Selected place of the list: a folder (which implies its mailbox), otherwise the INBOX of one or all mailboxes.
	private function place(?array $values = null): array
	{
		$values ??= $this->getRequest()->getParams();
		$valid = static fn($value) => $value === null || $value === '' ? null : (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) ?: false);
		[$mailboxId, $folderId] = [$valid($values['mailbox'] ?? null), $valid($values['folder'] ?? null)];
		if ($mailboxId === false || $folderId === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
		$folder = $folderId !== null ? $this->inbox()->folder($folderId) : null;
		return [$folder ? (int)$folder['id'] : $mailboxId, $folder];
	}

	/**
	 * List context carried from the list into a message and back: place, filter and page, validated again on each use. A
	 * place that is no longer valid (another folder, a withdrawn release) is dropped. all=1 marks the combined list of all
	 * inboxes, which has no place of its own; it only keeps the way back and never widens what a list or an action covers.
	 */
	private function context(array $values): array
	{
		try { [$mailboxId, $folder] = $this->place($values); } catch (RuntimeException $exception) { [$mailboxId, $folder] = [null, null]; }
		if ($folder === null && $mailboxId !== null && !$this->inbox()->member($mailboxId)) $mailboxId = null;
		$filter = Mail_Model_Inbox::filter($values);
		$page = filter_var($values['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 100000]]) ?: null;
		$all = ($values['all'] ?? '') === '1' && $folder === null && $mailboxId === null && ($values['folder'] ?? '') === '' && ($values['mailbox'] ?? '') === '';
		return array_filter(['folder' => $folder ? (int)$folder['folderid'] : null, 'mailbox' => $folder ? null : $mailboxId, 'all' => $all ? '1' : null, 'q' => $filter['q'], 'unread' => $filter['unread'] ? '1' : null,
			'attachments' => $filter['attachments'] ? '1' : null, 'removed' => $filter['removed'] ? '1' : null, 'from' => $filter['from'], 'to' => $filter['to'], 'work' => $filter['work'], 'page' => $page],
			static fn($value) => $value !== null && $value !== '');
	}

	// Sync problems of the member mailboxes and the worker state; administrators see the setup hints, nobody sees secrets.
	private function status(array $mailboxes): array
	{
		$problems = $importing = [];
		foreach ($mailboxes as $mailbox) {
			$state = Mail_Service_Mailbox::status($mailbox);
			if ($state === 'importing') $importing[] = $mailbox;
			elseif ($mailbox['imaphost'] && (int)$mailbox['syncenabled'] && (int)$mailbox['syncblocked']) $problems[] = ['status' => $state] + $mailbox;
		}
		$service = null;
		try { $service = new Mail_Service_Mailbox(); } catch (RuntimeException $exception) {}
		$syncing = (bool)array_filter($mailboxes, static fn($mailbox) => $mailbox['imaphost'] && (int)$mailbox['syncenabled']);
		return ['problems' => $problems, 'importing' => $importing, 'manage' => $service && $service->available(),
			'worker' => $syncing ? (new Mail_Model_Worker(Mail_Model_Database::adapter()))->banner($service && $service->admin()) : null];
	}

	// Read state changes are POST requests with the CSRF token (Application_Plugin_Csrf); opening a message changes nothing.
	private function post(): void
	{
		if (!$this->getRequest()->isPost()) throw new RuntimeException('MAIL_NOT_FOUND', 405);
	}

	public function readAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$this->inbox()->mark($id, true);
			$context = $this->context($this->getRequest()->getPost());
		} catch (Exception $exception) { return $this->failure($exception); }
		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->_helper->viewRenderer->setNoRender(true);
			$this->_helper->layout->disableLayout();
			$this->getResponse()->setHeader('Content-Type', 'application/json', true)->setBody('{"seen":true}');
			return;
		}
		$this->back(['action' => 'message', 'id' => $id] + $context);
	}

	public function unreadAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$this->inbox()->mark($id, false);
			$message = $this->inbox()->message($id);
			$context = $this->context($this->getRequest()->getPost());
		} catch (Exception $exception) { return $this->failure($exception); }
		$context = $this->home($message, $context);
		$this->back(['action' => 'index'] + $context + ['notice' => 'unread']);
	}

	// Marks the unread messages of the current list (folder or mailbox and filter) as read.
	public function readallAction()
	{
		try {
			$this->post();
			[$mailboxId, $folder] = $this->place($this->getRequest()->getPost());
			// An invalid request filter would widen the action to every message of the list; refused instead of ignored.
			$work = $this->getRequest()->getPost('work', '');
			if ($work !== '' && !in_array($work, Mail_Model_Inbox::WORK_FILTERS, true)) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$filter = Mail_Model_Inbox::filter($this->getRequest()->getPost());
			$this->inbox()->markAll($mailboxId, $filter, $this->zone(), $folder);
			$context = $this->context($this->getRequest()->getPost());
		} catch (Exception $exception) { return $this->failure($exception); }
		unset($context['page']);
		$this->back(['action' => 'index'] + $context + ['notice' => 'readall']);
	}

	/**
	 * Shared processing of a request: one click, no dialog. The revision of the state the user saw guards against outdated
	 * views; a conflict shows the message with its current state. After „done“ the list follows, otherwise the message.
	 */
	public function workAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$action = (string)$this->getRequest()->getPost('op', '');
			$revision = filter_var($this->getRequest()->getPost('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]);
			if ($revision === false) throw new RuntimeException('MAIL_NOT_FOUND', 404);
			$target = $action === 'assign' ? $this->id('user') : null;
			$context = $this->context($this->getRequest()->getPost());
			try {
				$this->inbox()->work($id, $action, $revision, $target);
				$notice = 'work_' . $action;
			} catch (RuntimeException $exception) {
				if ($exception->getCode() !== 409) throw $exception;
				$notice = 'conflict';
			}
			if ($notice === 'work_done') $context = $this->home($this->inbox()->message($id), $context);
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(($notice === 'work_done' ? ['action' => 'index'] : ['action' => 'message', 'id' => $id]) + $context + ['notice' => $notice]);
	}

	// The owner of a personal mailbox retrieves a folder that is not retrieved automatically; back to that folder.
	public function folderAction()
	{
		try {
			$this->post();
			$folder = $this->inbox()->folder($this->id('folder'));
			if (!$this->mailboxes()) throw new RuntimeException('MAIL_DENIED', 403);
			$this->mailboxes()->folder((int)$folder['id'], (int)$folder['folderid'], true);
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'index', 'folder' => (int)$folder['folderid'], 'notice' => 'folder']);
	}

	private function mailboxes(): ?Mail_Service_Mailbox
	{
		try { return new Mail_Service_Mailbox(); } catch (RuntimeException $exception) { return null; }
	}

	// Without a list context (a direct link) the way back leads to the folder of the message.
	private function home(array $message, array $context): array
	{
		if (isset($context['folder']) || isset($context['mailbox']) || isset($context['all'])) return $context;
		return ($message['folderid'] !== null ? ['folder' => (int)$message['folderid']] : ['mailbox' => (int)$message['mailboxid']]) + $context;
	}

	private function back(array $params): void
	{
		$query = array_diff_key($params, ['action' => 1, 'id' => 1]);
		$url = $this->view->url(['module' => 'mail', 'controller' => 'index', 'action' => $params['action']] + (isset($params['id']) ? ['id' => $params['id']] : []), 'default', true);
		$this->_helper->redirector->gotoUrl($url . ($query ? '?' . http_build_query($query) : ''), ['prependBase' => false]);
	}

	private function notice(): ?string
	{
		$notice = (string)$this->_getParam('notice', '');
		return in_array($notice, ['unread', 'readall', 'folder', 'work_done'], true) ? $notice : null;
	}

	public function messageAction()
	{
		try {
			$message = $this->inbox()->message($this->id('id'));
			$html = $message['bodyhtml'] !== null ? DEEC_Mail_Html::sanitize($message['bodyhtml']) : null;
			if ($html !== null && trim(strip_tags($html['html'], '<img>')) === '') $html = null;
			$format = $html !== null && $this->_getParam('format') !== 'text' ? 'html' : 'text';
			$context = $this->home($message, $this->context($this->getRequest()->getQuery()));
			$notice = (string)$this->_getParam('notice', '');
			$this->view->assign(['message' => $message, 'html' => $html, 'format' => $format, 'zone' => $this->zone(), 'id' => (int)$message['id'], 'unverified' => $this->inbox()->unverifiedAttachments($message),
				'context' => $context, 'editors' => $this->inbox()->editors($message),
				'notice' => in_array($notice, ['work_take', 'work_reopen', 'work_release', 'work_assign', 'conflict'], true) ? $notice : null]);
			if ($format === 'html') $this->view->srcdoc = DEEC_Mail_Html::document($html['html'], str_replace('_', '-', (string)Zend_Registry::get('Zend_Locale')));
		} catch (Exception $exception) { $this->failure($exception); }
	}

	public function attachmentAction()
	{
		try {
			if (!in_array($this->getRequest()->getMethod(), ['GET', 'HEAD'], true)) throw new RuntimeException('MAIL_NOT_FOUND', 405);
			$file = $this->inbox()->attachment($this->id('id'));
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		$fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $file['filename']);
		// Never rendered inline: the declared type of an untrusted attachment is not used.
		$this->getResponse()
			->setHeader('Content-Type', 'application/octet-stream', true)
			->setHeader('Content-Disposition', 'attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($file['filename']), true)
			->setHeader('Content-Length', (string)strlen($file['content']), true)
			->setHeader('X-Content-Type-Options', 'nosniff', true)
			->setHeader('Cache-Control', 'private, no-store', true)
			->setBody($this->getRequest()->getMethod() === 'HEAD' ? '' : $file['content']);
	}

	private function zone(): DateTimeZone
	{
		$config = Zend_Registry::isRegistered('Config') ? Zend_Registry::get('Config') : [];
		try { return new DateTimeZone((string)($config['timezone'] ?? 'UTC')); } catch (Exception $exception) { return new DateTimeZone('UTC'); }
	}

	private function failure(Exception $exception): void
	{
		$code = $exception instanceof RuntimeException && in_array($exception->getCode(), [403, 404, 405, 409], true) ? $exception->getCode() : 500;
		// Message content and SQL values stay out of diagnostics.
		if ($code === 500) error_log('Mail view failed: ' . get_class($exception));
		$this->getResponse()->setHttpResponseCode($code);
		if ($code === 405) $this->getResponse()->setHeader('Allow', in_array($this->getRequest()->getActionName(), ['read', 'unread', 'readall', 'folder', 'work'], true) ? 'POST' : 'GET, HEAD', true);
		$this->view->mailError = $this->view->translate([403 => 'MAIL_DENIED', 409 => 'MAIL_ATTACHMENT_UNVERIFIED', 500 => 'MAIL_FAILED'][$code] ?? 'MAIL_NOT_FOUND');
		$this->_helper->viewRenderer->setRender('error');
	}
}
