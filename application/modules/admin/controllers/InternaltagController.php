<?php

class Admin_InternaltagController extends DEEC_Controller_AdminAction
{
	public function init()
	{
		$this->catalog();
		if (!in_array($this->getRequest()->getActionName(), ['index', 'preview', 'apply'], true)) throw new Zend_Controller_Action_Exception('Not found', 404);
		parent::init();
		$this->view->toolbar = null;
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		$this->view->headScript()->appendFile($this->view->baseUrl() . '/js/internal-tags.js?v=' . substr(hash_file('sha256', dirname(__DIR__, 4) . '/js/internal-tags.js'), 0, 12));
	}

	protected function shouldPrepareAttachmentDirectory(): bool { return false; }

	private function catalog(): string
	{
		$catalog = $this->_getParam('catalog', 'contacts');
		if (!is_string($catalog) || !in_array($catalog, ['contacts', 'items'], true)) throw new Zend_Controller_Action_Exception('Not found', 404);
		if (!Application_Model_DbTable_Tag::canManage($catalog)) throw new Zend_Controller_Action_Exception('Forbidden', 403);
		return $catalog;
	}

	private function tagDb(): Application_Model_DbTable_Tag
	{
		return (new Application_Model_DbTable_Tag())->setClientId((int)Zend_Registry::get('User')['clientid']);
	}

	public function indexAction()
	{
		if (!$this->getRequest()->isGet()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$catalog = $this->catalog();
		$all = $this->tagDb()->managementList($catalog);
		$integrity = $this->tagDb()->integrityState($catalog)['report'];
		$query = $this->_getParam('q', ''); $usage = $this->_getParam('usage', 'all');
		$order = $this->_getParam('order', 'title'); $sort = $this->_getParam('sort', 'ASC');
		if (!is_string($query) || !mb_check_encoding($query, 'UTF-8') || !in_array($usage, ['all', 'used', 'unused'], true)
			|| !in_array($order, ['title', 'uses', 'created', 'modified'], true) || !in_array($sort, ['ASC', 'DESC'], true)) throw new Zend_Controller_Action_Exception('Invalid request', 400);
		$query = mb_substr($query, 0, 255, 'UTF-8');
		$queryKey = mb_convert_case(Normalizer::normalize($query), MB_CASE_FOLD, 'UTF-8');
		$rows = array_values(array_filter($all, static fn($row) => ($query === '' || mb_strpos(mb_convert_case(Normalizer::normalize((string)$row['title']), MB_CASE_FOLD, 'UTF-8'), $queryKey, 0, 'UTF-8') !== false)
			&& ($usage === 'all' || ($usage === 'used' ? (int)$row['uses'] > 0 : (int)$row['uses'] === 0))));
		usort($rows, static function($a, $b) use ($order, $sort) {
			$left = $order === 'title' ? mb_convert_case((string)$a[$order], MB_CASE_FOLD, 'UTF-8') : $a[$order];
			$right = $order === 'title' ? mb_convert_case((string)$b[$order], MB_CASE_FOLD, 'UTF-8') : $b[$order];
			$result = ($left <=> $right) ?: ((int)$a['id'] <=> (int)$b['id']);
			return $sort === 'ASC' ? $result : -$result;
		});
		$limit = (int)$this->_getParam('limit', 25); if (!in_array($limit, [10, 25, 50, 100], true)) $limit = 25;
		$page = max(1, (int)$this->_getParam('page', 1)); if ($page > max(1, ceil(count($rows) / $limit))) $page = 1;
		$controls = new Admin_Form_Internaltag();
		$pagination = $this->_helper->Pagination->getPagination($controls, ['page' => $page, 'limit' => $limit], count($rows), count(array_slice($rows, ($page - 1) * $limit, $limit)));
		$list = new Admin_Model_List_Internaltags(['view' => $this->view, 'module' => 'admin', 'controller' => 'internaltag',
			'items' => array_slice($rows, ($page - 1) * $limit, $limit), 'pagination' => $pagination, 'context' => ['catalog' => $catalog, 'controls' => new Admin_Form_Internaltag(true)]]);
		$merged = (int)$this->_getParam('merged', 0);
		$merged = array_filter($all, static fn($row) => (int)$row['id'] === $merged);
		$this->view->assign(['catalog' => $catalog, 'query' => $query, 'usage' => $usage, 'order' => $order, 'sort' => $sort, 'mergedTag' => $merged ? reset($merged) : null,
			'tagList' => $list, 'tagChoices' => $all, 'controls' => $controls, 'pagination' => $pagination, 'integrity' => $integrity,
			'counts' => ['all' => count($all), 'used' => count(array_filter($all, static fn($row) => (int)$row['uses'] > 0)), 'unused' => count(array_filter($all, static fn($row) => (int)$row['uses'] === 0))]]);
		$this->assignMessages();
	}

	public function previewAction()
	{
		$this->disableView();
		try {
			if (!$this->getRequest()->isGet()) throw new DomainException('MESSAGES_INVALID_REQUEST', 405);
			$catalog = $this->catalog();
			foreach (['clientid', 'shopid', 'parent_module', 'parent_controller'] as $field) if ($this->_getParam($field) !== null) throw new DomainException('MESSAGES_INVALID_REQUEST');
			$operation = $this->_getParam('operation'); $title = $this->_getParam('title', ''); $ids = $this->_getParam('ids', []);
			$kinds = $this->_getParam('kinds', []);
			$target = filter_var($this->_getParam('targetid', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
			if (!is_string($operation) || !is_string($title) || !is_array($ids) || count($ids) > 100 || $target === false || !is_array($kinds)) throw new DomainException('MESSAGES_INVALID_REQUEST');
			if ($operation === 'cleanup' && array_diff(array_keys($this->getRequest()->getQuery()), ['catalog', 'operation', 'ids', 'title', 'targetid', 'kinds'])) throw new DomainException('MESSAGES_INVALID_REQUEST');
			$preview = $this->tagDb()->managementPreview($catalog, $operation, $ids, $title, $target, false, $kinds);
			$session = new Zend_Session_Namespace('internalTagPreviews');
			$pending = array_filter((array)$session->pending, static fn($entry) => $entry['expires'] >= time());
			$pending = array_slice($pending, -19, null, true);
			$token = bin2hex(random_bytes(24));
			$pending[$token] = ['catalog' => $catalog, 'actor' => $this->actor(), 'expires' => time() + 900, 'preview' => $preview];
			$session->pending = $pending;
			unset($preview['fingerprint'], $preview['missing'], $preview['candidate_ids']);
			return $this->_helper->json(['ok' => true, 'token' => $token, 'preview' => $preview]);
		} catch (Throwable $error) { return $this->failure($error); }
	}

	public function applyAction()
	{
		$this->disableView();
		try {
			if (!$this->getRequest()->isPost()) throw new DomainException('MESSAGES_INVALID_REQUEST', 405);
			$catalog = $this->catalog();
			$post = (array)$this->getRequest()->getPost();
			if (array_diff(array_keys($post), ['token', 'confirm']) || ($post['confirm'] ?? '') !== '1' || !is_string($post['token'] ?? null)) throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
			$session = new Zend_Session_Namespace('internalTagPreviews');
			$pending = (array)$session->pending;
			$entry = $pending[$post['token']] ?? null;
			if (!$entry || $entry['expires'] < time() || $entry['actor'] !== $this->actor() || $entry['catalog'] !== $catalog) throw new DomainException('MESSAGES_TAG_PREVIEW_STALE', 409);
			$result = $entry['result'] ?? $this->tagDb()->executeManagement($catalog, $entry['preview']);
			$pending[$post['token']]['result'] = $result;
			$session->pending = $pending;
			if (!isset($entry['result'])) $this->_flashMessenger->addMessage('MESSAGES_SAVED');
			$result['message'] = $this->view->translate('MESSAGES_SAVED');
			return $this->_helper->json($result);
		} catch (Throwable $error) { return $this->failure($error); }
	}

	private function actor(): array
	{
		$user = Zend_Registry::get('User');
		return [(int)$user['id'], (int)$user['clientid']];
	}

	private function failure(Throwable $error)
	{
		$status = $error instanceof DomainException ? ($error->getCode() ?: 400) : ($error instanceof Zend_Controller_Action_Exception ? $error->getCode() : 500);
		if ($error instanceof InvalidArgumentException) $status = 400;
		$message = $status === 500 ? 'MESSAGES_SAVE_FAILED' : ($error instanceof Zend_Controller_Action_Exception ? 'MESSAGES_ACCESS_DENIED' : $error->getMessage());
		if ($error instanceof InvalidArgumentException) $message = 'MESSAGES_INVALID_REQUEST';
		if ($status === 500) error_log('Internal tag management failed: ' . get_class($error));
		$this->getResponse()->setHttpResponseCode($status);
		return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($message)]);
	}
}
