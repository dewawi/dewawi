<?php

/**
 * The public media of the tenant's websites: the legacy media manager page (index) and the selection of fields
 * (Application_Service_PublicMedia, js/media-picker.js). select, get and preview read; upload, publish and withdraw
 * are POST with the session token (Application_Plugin_Csrf) and answer with the selection again.
 */
class Admin_MediaController extends DEEC_Controller_AdminAction
{
	private const PICKER = ['select', 'get', 'preview', 'upload', 'publish', 'withdraw'];
	private const POSTS = ['upload', 'publish', 'withdraw'];

	private ?Application_Service_PublicMedia $media = null;

	public function init()
	{
		$params = $this->_getAllParams();
		$action = $this->getRequest()->getActionName();

		$this->_date = date('Y-m-d H:i:s');

		$this->view->id = isset($params['id']) ? $params['id'] : 0;
		$this->view->action = $params['action'];
		$this->view->controller = $params['controller'];
		$this->view->module = $params['module'];
		$this->view->user = $this->_user = Zend_Registry::get('User');

		if (in_array($action, self::PICKER, true)) {
			$this->_helper->layout->disableLayout();
			$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
			if (in_array($action, self::POSTS, true) !== $this->getRequest()->isPost()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
			$this->media = Application_Service_PublicMedia::admin();
			if (!$this->media) throw new Zend_Controller_Action_Exception('Forbidden', 403);
			return;
		}

		$this->view->mainmenu = $this->_helper->MainMenu->getMainMenu();
		$this->_flashMessenger = $this->_helper->getHelper('FlashMessenger');

		if ($action !== 'delete') {
			$this->view->dirwritable = $this->_helper->Directory->isWritable($this->view->id, 'item', $this->_flashMessenger);
			$this->view->dirwritable = $this->_helper->Directory->isWritable($this->view->id, 'media', $this->_flashMessenger);
			$this->view->dirwritable = $this->_helper->Directory->isWritable($this->view->id, 'export', $this->_flashMessenger);
		}
	}

	public function indexAction()
	{
		if($this->getRequest()->isPost()) $this->_helper->getHelper('layout')->disableLayout();
		$this->view->messages = $this->_flashMessenger->getMessages();
	}

	// The selection in the dialog of a field: public files (or documents to publish) found by search, folder and page.
	public function selectAction()
	{
		$this->choice();
	}

	// What a field shows of its values (JSON): name, folder, preview, or that a value is unavailable.
	public function getAction()
	{
		$values = $this->_getParam('values', []);
		$items = $this->media->describe(is_array($values) ? array_filter($values, 'is_string') : [], $this->kind(), $this->base());
		$this->_helper->json(['ok' => true, 'items' => array_map(fn(array $item) => $this->shown($item), $items)]);
	}

	// A picture shown in the selection (its smallest variant): only a public picture of the tenant.
	public function previewAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		try {
			$path = $this->media->preview((string)$this->_getParam('ref', ''), $this->base());
		} catch (DomainException | RuntimeException $exception) {
			throw new Zend_Controller_Action_Exception('Not found', 404);
		}
		$this->getResponse()->setHeader('Content-Type', (string)(new finfo(FILEINFO_MIME_TYPE))->file($path), true)->setHeader('X-Content-Type-Options', 'nosniff', true)
			->setHeader('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'", true)->setHeader('Content-Length', (string)filesize($path), true)
			->setBody($this->getRequest()->getMethod() === 'HEAD' ? '' : (string)file_get_contents($path));
	}

	public function uploadAction()
	{
		$files = $_FILES['files'] ?? null;
		$results = [];
		$chosen = [];
		if (is_array($files) && is_array($files['name'] ?? null)) {
			foreach ($files['name'] as $key => $name) {
				if (!is_string($name) || $name === '') continue;
				$tmp = (string)($files['tmp_name'][$key] ?? '');
				try {
					if ((int)($files['error'][$key] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) throw new DomainException('MEDIA_TYPE');
					$result = $this->media->upload($name, $tmp, $this->kind(), $this->base());
					$results[] = ['name' => $name, 'result' => $result['result']];
					$chosen[] = $this->shown($result['item']);
				} catch (DomainException $exception) {
					$results[] = ['name' => $name, 'result' => $exception->getMessage()];
				}
			}
		}
		if (!$results) $results[] = ['name' => '', 'result' => 'MEDIA_NOTHING'];
		$this->choice($results, $chosen);
	}

	public function publishAction()
	{
		$results = [];
		$chosen = [];
		try {
			if ($this->_getParam('confirm') !== '1') throw new DomainException('MEDIA_CONFIRM');
			$result = $this->media->publish((int)$this->_getParam('document', 0), $this->kind());
			$results[] = ['name' => $result['item']['name'], 'result' => $result['result'] === 'added' ? 'published' : 'present'];
			$chosen[] = $this->shown($result['item']);
		} catch (DomainException $exception) {
			$results[] = ['name' => '', 'result' => $exception->getMessage()];
		}
		$this->choice($results, $chosen);
	}

	public function withdrawAction()
	{
		$ref = (string)$this->_getParam('ref', '');
		try {
			$this->media->withdraw($ref);
			$results = [['name' => basename($ref), 'result' => 'withdrawn']];
		} catch (DomainException $exception) {
			$results = [['name' => basename($ref), 'result' => $exception->getMessage(), 'uses' => $exception->getMessage() === 'MEDIA_IN_USE' ? $this->media->uses($ref) : []]];
		}
		$this->choice($results);
	}

	// The selection with the results of a change and the files it added (chosen at once when the field takes one).
	private function choice(array $results = [], array $chosen = []): void
	{
		$kind = $this->kind();
		$base = $this->base();
		$source = $this->_getParam('source') === 'documents' ? 'documents' : 'media';
		$library = $base === '' ? $this->media->library() : null;
		$query = trim((string)$this->_getParam('q', ''));
		$show = in_array($this->_getParam('show'), ['image', 'document'], true) && $kind === 'file' ? (string)$this->_getParam('show') : '';
		$this->view->assign([
			'kind' => $kind, 'base' => $base, 'multiple' => $this->_getParam('multiple') === '1', 'query' => $query, 'show' => $show, 'source' => $library ? $source : 'media',
			'folder' => (string)$this->_getParam('folder', ''), 'results' => $results, 'chosen' => $chosen, 'library' => (bool)$library,
			'documents' => $library && $source === 'documents' && $query !== '' ? array_slice($library->search($query), 0, 20) : [],
			'publish' => $library && $source === 'documents' ? $library->entry((int)$this->_getParam('document', 0)) : null,
		]);
		if ($this->view->source === 'media') {
			$found = $this->media->find($query, $show === 'image' ? 'image' : $kind, $base === '' ? (string)$this->_getParam('folder', '') : '', (int)$this->_getParam('page', 1), $base, $show === 'document');
			$found['items'] = array_map(fn(array $item) => $this->shown($item), $found['items']);
			$this->view->found = $found;
		}
		$this->_helper->viewRenderer->setRender('select');
	}

	// What the browser learns of a file: never its stored path.
	private function shown(array $item): array
	{
		if (empty($item['available'])) return ['value' => $item['value'] ?? '', 'available' => false];
		return ['ref' => $item['ref'], 'available' => true, 'name' => $item['name'], 'title' => $item['title'], 'folder' => $item['folder'], 'image' => $item['image'], 'size' => $item['size'],
			'preview' => $item['image'] ? $this->view->url(['module' => 'admin', 'controller' => 'media', 'action' => 'preview'], null, true) . '?' . http_build_query(['ref' => $item['ref'], 'base' => $this->base(), 'v' => $item['modified']]) : null,
			'withdraw' => $item['folder'] === Application_Service_PublicMedia::FOLDER && $this->base() === ''];
	}

	private function kind(): string
	{
		return $this->_getParam('kind') === 'file' ? 'file' : 'image';
	}

	private function base(): string
	{
		$base = (string)$this->_getParam('base', '');
		return preg_match('~^[a-z0-9_-]{1,40}$~D', $base) ? $base : '';
	}
}
