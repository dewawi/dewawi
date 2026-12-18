<?php

/**
 * Settings > Company and users > Artificial intelligence > Company knowledge (Mail_Service_Knowledge): the documents of
 * the administrator's home tenant that reply suggestions may use. The same administrators as the AI page (Admin_Service_Ai)
 * upload files on purpose, change title, version, validity and release, and withdraw versions; each change is an
 * explicit POST with the global CSRF token (a change of a version also with the revision the form showed), answered by a
 * redirect. Files are only downloaded through this controller; there are no public links.
 */
class Admin_KnowledgeController extends DEEC_Controller_AdminAction
{
	private const ACTIONS = ['index' => ['GET', 'HEAD'], 'file' => ['GET', 'HEAD'], 'upload' => ['POST'], 'update' => ['POST'], 'withdraw' => ['POST'], 'reread' => ['POST']];
	private Mail_Service_Knowledge $knowledge;

	public function init()
	{
		$service = Admin_Service_Ai::current();
		if (!$service) throw new Zend_Controller_Action_Exception('Forbidden', 403);
		$methods = self::ACTIONS[$this->getRequest()->getActionName()] ?? null;
		if ($methods === null) throw new Zend_Controller_Action_Exception('Not found', 404);
		if (!in_array($this->getRequest()->getMethod(), $methods, true)) {
			$this->getResponse()->setHeader('Allow', implode(', ', $methods), true);
			throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		}
		$this->knowledge = $service->knowledge();
		parent::init();
		$this->view->toolbar = null;
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
	}

	protected function shouldPrepareAttachmentDirectory(): bool { return false; }

	public function indexAction()
	{
		$this->view->assign(['documents' => $this->knowledge->documents(), 'reader' => Mail_Service_Text::reader() !== null]);
		$this->assignMessages();
	}

	public function uploadAction()
	{
		$this->apply(function (): array {
			$files = self::files($_FILES['files'] ?? null);
			if (!$files) return ['type' => 'warning', 'message' => 'ADMIN_KNOWLEDGE_NONE_CHOSEN'];
			$result = $this->knowledge->upload($files);
			$messages = [];
			if ($result['added']) $messages[] = ['type' => 'success', 'message' => sprintf($this->view->translate('ADMIN_KNOWLEDGE_ADDED'), count($result['added']))];
			$unreadable = array_column(array_filter($result['added'], static fn(array $file) => !in_array($file['status'], Mail_Service_Knowledge::READABLE, true)), 'title');
			if ($unreadable) $messages[] = ['type' => 'warning', 'message' => sprintf($this->view->translate('ADMIN_KNOWLEDGE_UNREADABLE_FILES'), implode(', ', $unreadable))];
			foreach (['duplicate' => 'ADMIN_KNOWLEDGE_DUPLICATE', 'unsupported' => 'ADMIN_KNOWLEDGE_UNSUPPORTED', 'skipped' => 'ADMIN_KNOWLEDGE_SKIPPED'] as $key => $text) {
				if ($result[$key]) $messages[] = ['type' => 'warning', 'message' => sprintf($this->view->translate($text), implode(', ', $result[$key]))];
			}
			return $messages;
		});
	}

	public function updateAction()
	{
		$post = $this->getRequest()->getPost();
		$this->apply(function () use ($post): array {
			$this->knowledge->update($this->id('id'), $this->id('revision'), array_map(static fn($value) => is_string($value) ? $value : '', array_intersect_key($post, array_flip(['title', 'label', 'language', 'validfrom', 'validuntil', 'audience', 'external']))));
			return ['type' => 'success', 'message' => 'ADMIN_KNOWLEDGE_SAVED'];
		});
	}

	public function withdrawAction()
	{
		$this->apply(function (): array {
			if ($this->getRequest()->getPost('confirm') !== '1') return ['type' => 'warning', 'message' => 'ADMIN_KNOWLEDGE_CONFIRM'];
			$this->knowledge->withdraw($this->id('id'), $this->id('revision'));
			return ['type' => 'success', 'message' => 'ADMIN_KNOWLEDGE_WITHDRAWN_DONE'];
		});
	}

	// Reads a version again once the PDF reader is set up: the same version, no new upload.
	public function rereadAction()
	{
		$this->apply(function (): array {
			$status = $this->knowledge->reread($this->id('id'), $this->id('revision'));
			return in_array($status, Mail_Service_Knowledge::READABLE, true) ? ['type' => 'success', 'message' => 'ADMIN_KNOWLEDGE_REREAD_DONE'] : ['type' => 'warning', 'message' => 'ADMIN_KNOWLEDGE_REREAD_UNREADABLE'];
		});
	}

	public function fileAction()
	{
		try { $file = $this->knowledge->file($this->id('id')); }
		catch (RuntimeException $exception) { throw new Zend_Controller_Action_Exception('Not found', 404); }
		$this->_helper->viewRenderer->setNoRender(true);
		$this->_helper->layout->disableLayout();
		Mail_Model_Database::download($this->getResponse(), $file['filename'], $file['content'], $this->getRequest()->getMethod() === 'HEAD');
	}

	private function id(string $name): int
	{
		return (int)filter_var($this->getRequest()->getParam($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647, 'default' => -1]]);
	}

	// The uploaded files of a multiple file field (also a chosen folder), one entry each.
	private static function files($field): array
	{
		if (!is_array($field) || !is_array($field['name'] ?? null)) return [];
		$files = [];
		foreach (array_keys($field['name']) as $index) {
			if (!is_string($field['name'][$index] ?? null) || !is_string($field['tmp_name'][$index] ?? null)) continue;
			$files[] = ['name' => $field['name'][$index], 'type' => (string)($field['type'][$index] ?? ''), 'tmp_name' => $field['tmp_name'][$index], 'size' => (int)($field['size'][$index] ?? 0), 'error' => (int)($field['error'][$index] ?? UPLOAD_ERR_NO_FILE)];
		}
		return $files;
	}

	// Runs a change and returns to the page with its messages; refusals are shown, other errors stay generic.
	private function apply(callable $change): void
	{
		try {
			$messages = $change();
			foreach (isset($messages['type']) ? [$messages] : $messages as $message) $this->_flashMessenger->addMessage($message);
		} catch (DomainException $exception) {
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => 'ADMIN_' . $exception->getMessage()]);
		} catch (RuntimeException $exception) {
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => $exception->getCode() === 404 ? 'ADMIN_KNOWLEDGE_GONE' : 'ADMIN_KNOWLEDGE_FAILED']);
		} catch (Throwable $exception) {
			error_log('Admin knowledge: ' . get_class($exception));
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => 'ADMIN_KNOWLEDGE_FAILED']);
		}
		$this->_helper->redirector->gotoSimple('index', 'knowledge', 'admin');
	}
}
