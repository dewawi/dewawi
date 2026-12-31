<?php

/**
 * Settings > Company and users > Artificial intelligence: the own AI access of the administrator's home tenant
 * (Admin_Service_Ai). The page is read only; save, remove and test are explicit POST requests with the global CSRF
 * token and the revision of the form (the reply guidelines: their version), answered by a redirect. Nothing posted is shown again, the key field stays empty.
 */
class Admin_AiController extends DEEC_Controller_AdminAction
{
	private const ACTIONS = ['index' => ['GET', 'HEAD'], 'save' => ['POST'], 'remove' => ['POST'], 'test' => ['POST'], 'guideline' => ['POST'], 'sources' => ['POST'], 'autosuggest' => ['POST']];
	private Admin_Service_Ai $ai;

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
		$this->ai = $service;
		parent::init();
		$this->view->toolbar = null;
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
	}

	protected function shouldPrepareAttachmentDirectory(): bool { return false; }

	public function indexAction()
	{
		$this->view->state = $this->ai->state((bool)$this->_getParam('statistics'));
		$this->assignMessages();
	}

	public function saveAction()
	{
		$post = $this->getRequest();
		$this->apply(fn() => $this->ai->save($this->revision(), is_string($post->getPost('key')) ? $post->getPost('key') : '', $post->getPost('enabled') === '1',
			is_string($post->getPost('dailylimit')) ? $post->getPost('dailylimit') : ''), 'ADMIN_AI_SAVED');
	}

	public function removeAction()
	{
		$this->apply(fn() => $this->ai->remove($this->revision(), $this->getRequest()->getPost('confirm') === '1'), 'ADMIN_AI_REMOVED');
	}

	public function testAction()
	{
		$this->apply(function (): array {
			$result = $this->ai->test($this->revision());
			return ['type' => $result === 'ok' ? 'success' : 'warning', 'message' => 'ADMIN_AI_TEST_' . strtoupper($result)];
		}, null);
	}

	public function guidelineAction()
	{
		$post = $this->getRequest();
		$this->apply(function () use ($post): array {
			$version = (int)filter_var($post->getPost('version'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'default' => -1]]);
			$saved = $this->ai->saveGuideline($version, is_string($post->getPost('text')) ? $post->getPost('text') : '') === 'saved';
			return ['type' => $saved ? 'success' : 'info', 'message' => $saved ? 'ADMIN_AI_GUIDELINE_SAVED' : 'ADMIN_AI_GUIDELINE_UNCHANGED'];
		}, null);
	}

	public function sourcesAction()
	{
		$this->apply(function (): array {
			$changed = $this->ai->saveSources($this->revision(), $this->getRequest()->getPost('attachments') === '1');
			return ['type' => $changed ? 'success' : 'info', 'message' => $changed ? 'ADMIN_AI_SOURCES_SAVED' : 'ADMIN_AI_SOURCES_UNCHANGED'];
		}, null);
	}

	// Replies prepared without a request (Admin_Service_Ai::saveAutosuggest()): on or off for the company.
	public function autosuggestAction()
	{
		$on = $this->getRequest()->getPost('autosuggest') === '1';
		$this->apply(fn() => $this->ai->saveAutosuggest($this->revision(), $on), $on ? 'ADMIN_AI_AUTOSUGGEST_SAVED_ON' : 'ADMIN_AI_AUTOSUGGEST_SAVED_OFF');
	}

	private function revision(): int
	{
		return (int)filter_var($this->getRequest()->getPost('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'default' => -1]]);
	}

	// Runs a change and returns to the page with one message; refusals of the service are shown, other errors stay generic.
	private function apply(callable $change, ?string $success): void
	{
		try {
			$message = $change();
			$this->_flashMessenger->addMessage(is_array($message) ? $message : ['type' => 'success', 'message' => $success]);
		} catch (DomainException $exception) {
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => $exception->getMessage()]);
		} catch (Throwable $exception) {
			error_log('Admin AI: ' . get_class($exception));
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => 'ADMIN_AI_FAILED']);
		}
		$this->_helper->redirector->gotoSimple('index', 'ai', 'admin');
	}
}
