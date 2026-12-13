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
			$mailboxId = $this->id('mailbox', true);
			$page = filter_var($this->_getParam('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
			$filter = Mail_Model_Inbox::filter($this->getRequest()->getParams());
			$mailboxes = $this->inbox()->mailboxes();
			$list = $this->inbox()->messages($mailboxId, $page, $filter, $this->zone());
			$this->view->assign(['mailboxes' => $mailboxes, 'mailboxId' => $mailboxId, 'filter' => $filter, 'list' => $list, 'zone' => $this->zone(), 'notice' => $this->notice()] + $this->status($mailboxes));
		} catch (Exception $exception) { $this->failure($exception); }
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
		} catch (Exception $exception) { return $this->failure($exception); }
		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->_helper->viewRenderer->setNoRender(true);
			$this->_helper->layout->disableLayout();
			$this->getResponse()->setHeader('Content-Type', 'application/json', true)->setBody('{"seen":true}');
			return;
		}
		$this->back(['action' => 'message', 'id' => $id]);
	}

	public function unreadAction()
	{
		try {
			$this->post();
			$id = $this->id('id');
			$this->inbox()->mark($id, false);
			$mailboxId = (int)$this->inbox()->message($id)['mailboxid'];
		} catch (Exception $exception) { return $this->failure($exception); }
		$this->back(['action' => 'index', 'mailbox' => $mailboxId, 'notice' => 'unread']);
	}

	// Marks the unread messages of the current list (mailbox and filter) as read.
	public function readallAction()
	{
		try {
			$this->post();
			$mailboxId = $this->id('mailbox', true);
			$filter = Mail_Model_Inbox::filter($this->getRequest()->getPost());
			$this->inbox()->markAll($mailboxId, $filter, $this->zone());
		} catch (Exception $exception) { return $this->failure($exception); }
		$filter = array_filter(['q' => $filter['q'], 'unread' => $filter['unread'] ? '1' : null, 'attachments' => $filter['attachments'] ? '1' : null, 'removed' => $filter['removed'] ? '1' : null, 'from' => $filter['from'], 'to' => $filter['to']], static fn($value) => $value !== null && $value !== '');
		$this->back(['action' => 'index'] + ($mailboxId ? ['mailbox' => $mailboxId] : []) + $filter + ['notice' => 'readall']);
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
		return in_array($notice, ['unread', 'readall'], true) ? $notice : null;
	}

	public function messageAction()
	{
		try {
			$message = $this->inbox()->message($this->id('id'));
			$html = $message['bodyhtml'] !== null ? DEEC_Mail_Html::sanitize($message['bodyhtml']) : null;
			if ($html !== null && trim(strip_tags($html['html'], '<img>')) === '') $html = null;
			$format = $html !== null && $this->_getParam('format') !== 'text' ? 'html' : 'text';
			$this->view->assign(['message' => $message, 'html' => $html, 'format' => $format, 'zone' => $this->zone(), 'id' => (int)$message['id'], 'unverified' => $this->inbox()->unverifiedAttachments($message)]);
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
		if ($code === 405) $this->getResponse()->setHeader('Allow', in_array($this->getRequest()->getActionName(), ['read', 'unread', 'readall'], true) ? 'POST' : 'GET, HEAD', true);
		$this->view->mailError = $this->view->translate([403 => 'MAIL_DENIED', 409 => 'MAIL_ATTACHMENT_UNVERIFIED', 500 => 'MAIL_FAILED'][$code] ?? 'MAIL_NOT_FOUND');
		$this->_helper->viewRenderer->setRender('error');
	}
}
