<?php

class Admin_PageController extends DEEC_Controller_AdminAction
{
	protected int $shopId = 0;
	protected string $pageType = '';
	// Draft the page is edited in (see Admin_Service_PageDraft), or null while it is edited directly.
	protected ?array $draft = null;

	protected function buildEditViewModel(int $id, array $row): array
	{
		$viewModel = parent::buildEditViewModel($id, $row);
		$shopId = (int)($row['shopid'] ?? 0);
		$shop = $shopId > 0 ? (new Admin_Model_DbTable_Shop())->getById($shopId) : null;
		$baseUrl = $shop ? $this->normalizeShopUrl((string)($shop['url'] ?? '')) : '';
		$path = null;

		if (($row['type'] ?? '') === 'home') {
			$path = '';
		} elseif ($shopId > 0) {
			$path = (new Admin_Model_DbTable_Slug())->getPath('shops', 'page', $shopId, $id);
		}

		$isPageActive = !empty($row['activated']);
		$isShopActive = !empty($shop['activated']);
		$previewUrl = $baseUrl !== '' && $path !== null
			? rtrim($baseUrl, '/') . ($path !== '' ? '/' . ltrim($path, '/') : '/')
			: '';

		$draftStatus = (new Admin_Service_PageDraft())->status($row, $this->draft);

		if ($draftStatus === 'changed') {
			$status = 'ADMIN_PAGE_STATUS_CHANGES';
		} elseif (!$isPageActive) {
			$status = 'ADMIN_PAGE_STATUS_DRAFT';
		} elseif (!$isShopActive) {
			$status = 'ADMIN_PAGE_STATUS_SHOP_INACTIVE';
		} elseif ($previewUrl === '') {
			$status = 'ADMIN_PAGE_STATUS_SLUG_MISSING';
		} else {
			$status = 'ADMIN_PAGE_STATUS_PUBLISHED';
		}

		$viewModel['pagePublication'] = [
			'published' => $isPageActive && $isShopActive && $previewUrl !== '',
			'previewUrl' => $isPageActive && $isShopActive ? $previewUrl : '',
			'status' => $status,
			'draftid' => $this->draft ? (int)$this->draft['id'] : 0,
			'changes' => $draftStatus === 'changed',
		];
		$viewModel['pagePreview'] = $shop ? $this->previewState($shop, $draftStatus) : null;
		$viewModel['breadcrumbTrail'] = array_merge(
			[['label' => $this->view->translate('PAGE'), 'url' => $this->view->url(['module' => 'admin', 'controller' => 'page', 'action' => 'index'], null, true)]],
			$shop ? [['label' => (string)$shop['title'], 'url' => $this->view->url(['module' => 'admin', 'controller' => 'shop', 'action' => 'edit', 'id' => $shopId], null, true)]] : [],
			[['label' => (string)($row['title'] ?? '')]]
		);

		return $viewModel;
	}

	protected function buildIndexView(): void
	{
		$this->buildListView([
			'viewKey' => 'pages',
			'list' => 'Admin_Model_List_Pages',
			'entity' => Admin_Model_Entity_Page::listConfig(),
		]);
	}

	protected function getCreateData(): array
	{
		return [
			'title' => $this->view->translate('ADMIN_NEW_PAGE'),
			'shopid' => (int)$this->_getParam('shopid', 0),
			'parentid' => (int)$this->_getParam('parentid', 0),
			'type' => (string)$this->_getParam('type', ''),
		];
	}

	protected function getEditForm(): array
	{
		$formData = parent::getEditForm();

		if (!isset(Admin_Form_Page::TYPES[$this->pageType])) {
			$formData['form']->addOptions('type', [$this->pageType => $this->pageType]);
		}

		if ($this->shopId <= 0) {
			return $formData;
		}

		$pageDb = new Admin_Model_DbTable_Page();
		$options = ['0' => 'ADMIN_MAIN_PAGE'] + $pageDb->getSelectOptions($this->shopId, (int)$this->view->id);

		$formData['form']->addOptions('parentid', $options, 'replace');
		$formData['options']['parentid'] = $options;

		return $formData;
	}

	protected function beforeCreate(array $data): array
	{
		$data['shopid'] = (int)($data['shopid'] ?? 0);
		$data['parentid'] = (int)($data['parentid'] ?? 0);
		$data['type'] = (string)($data['type'] ?? '');

		$db = new Admin_Model_DbTable_Page();

		$data['ordering'] = $db->getNextOrdering([
			'parentid' => $data['parentid'],
			'type' => $data['type'],
			'shopid' => $data['shopid'],
		]);

		return $data;
	}

	protected function prepareEditRow(array $row): array
	{
		$this->shopId = (int)($row['shopid'] ?? 0);
		$this->pageType = (string)($row['type'] ?? '');
		$drafts = new Admin_Service_PageDraft();
		$this->draft = $drafts->open($row);
		if ($this->draft) $row = array_replace($row, $drafts->fields($this->draft));

		if (empty($row['shopid']) || empty($row['id'])) {
			$row['slug'] = '';
			return $row;
		}

		$slugDb = new Admin_Model_DbTable_Slug();

		$slug = $slugDb->getSlug(
			'shops',
			'page',
			(int)$row['shopid'],
			(int)$row['id']
		);

		$row['slug'] = $slug['slug'] ?? '';

		return $row;
	}

	protected function afterCreate(int $id, array $data): void
	{
		if (empty($data['shopid']) || ($data['type'] ?? '') === 'home') {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();
		$slugDb->saveSlug(
			'shops',
			'page',
			(int)$data['shopid'],
			(int)$data['parentid'],
			$id,
			(string)$id
		);
	}

	// The copy receives its own public path and the content blocks of the original, with their nesting.
	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		$this->afterCreate($newId, $newRow);
		$this->copyBlocks(new Application_Model_DbTable_Pageblock(), $oldId, $newId, 0, 0);
	}

	private function copyBlocks(Application_Model_DbTable_Pageblock $db, int $oldPageId, int $newPageId, int $oldParentId, int $newParentId): void
	{
		foreach ($db->getBlocksByPageId($oldPageId, false, $oldParentId) as $block) {
			$data = array_diff_key($block, array_flip(['id', 'created', 'createdby', 'modified', 'modifiedby', 'locked', 'lockedtime']));
			$id = $db->create(['pageid' => $newPageId, 'parentid' => $newParentId] + $data);
			$this->copyBlocks($db, $oldPageId, $newPageId, (int)$block['id'], $id);
		}
	}

	// Page fields of a page edited in its draft are saved into the draft; the published page keeps its fields until publishing.
	protected function beforeEditSave(array $values, array $row): array
	{
		// The preview picture must be a public picture of this tenant; otherwise the previous picture stays.
		if (array_key_exists('image', $values)) {
			$media = Application_Service_PublicMedia::admin();
			try {
				if (!$media) throw new DomainException('MEDIA_UNAVAILABLE');
				$values['image'] = $media->reference((string)$values['image'], 'image');
			} catch (DomainException $e) {
				throw new DomainException('MESSAGES_MEDIA_UNAVAILABLE', 0, $e);
			}
		}
		$fields = array_intersect_key($values, array_flip(Admin_Service_PageDraft::FIELDS));
		if ($this->draft === null || !$fields) return $values;

		$drafts = new Admin_Service_PageDraft();
		$draft = $drafts->draftFor((int)$row['id']);
		if ($draft === null) return $values;
		$drafts->saveFields($draft, $fields);

		return array_diff_key($values, $fields);
	}

	protected function isPublicUrlError(string $message): bool
	{
		return $message === 'MESSAGES_MEDIA_UNAVAILABLE' || parent::isPublicUrlError($message);
	}

	public function publishAction()
	{
		return $this->changeDraft('publish', 'MESSAGES_PAGE_DRAFT_PUBLISHED');
	}

	public function discardAction()
	{
		return $this->changeDraft('discard', 'MESSAGES_PAGE_DRAFT_DISCARDED');
	}

	// Opens the preview on the website's own address (DEEC_Site_Preview): a token for the draft, or for the page while it is
	// edited directly, that the browser posts there at once. A POST with the CSRF token; the token never enters an address.
	public function previewAction()
	{
		$response = $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true)->setHeader('Referrer-Policy', 'no-referrer', true);
		if (!$this->getRequest()->isPost()) {
			$response->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			$this->disableView();
			return;
		}
		$this->_helper->layout->disableLayout();
		$id = (int)$this->_getParam('id', 0);
		try {
			if (!(new Admin_Model_DbTable_Page())->getById($id)) throw new DomainException('MESSAGES_PREVIEW_UNAVAILABLE');
			$this->view->preview = DEEC_Site_Preview::issue(Zend_Db_Table::getDefaultAdapter(), (int)Zend_Registry::get('User')['id'], $id);
		} catch (DomainException $e) {
			$response->setHttpResponseCode(409);
			$this->view->preview = null;
		}
	}

	// What the preview button tells before it is used: website, whether it is active, what the preview shows, or why it cannot.
	private function previewState(array $shop, string $draftStatus): array
	{
		$active = !empty($shop['activated']);
		$address = DEEC_Site_Context::parseCanonicalUrl((string)($shop['url'] ?? ''));
		$administration = $active ? [] : DEEC_Site_Resolver::administrationAddresses();
		$reason = null;
		if (!$address) $reason = 'ADMIN_PAGE_PREVIEW_NO_ADDRESS';
		elseif (!$active && (!$administration || (new DEEC_Site_Resolver())->coversAdministrationAddresses($address['url'], $administration))) $reason = 'ADMIN_PAGE_PREVIEW_NOT_SET_UP';
		return [
			'site' => (string)($shop['title'] ?? ''),
			'siteActive' => $active,
			'reason' => $reason,
			'shows' => ['changed' => 'ADMIN_PAGE_PREVIEW_SHOWS_CHANGES', 'published' => 'ADMIN_PAGE_PREVIEW_SHOWS_PUBLISHED'][$draftStatus] ?? 'ADMIN_PAGE_PREVIEW_SHOWS_UNPUBLISHED',
		];
	}

	// Publishing and discarding are deliberate form submissions (POST with the CSRF token) that return to the page editor.
	private function changeDraft(string $method, string $message)
	{
		$id = (int)$this->_getParam('id', 0);
		if (!$this->getRequest()->isPost()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			$this->disableView();
			return;
		}
		if (!(new Admin_Model_DbTable_Page())->getById($id)) {
			$this->_flashMessenger->addMessage($this->getNotFoundMessage());
			return $this->_helper->redirector->gotoSimple('index', 'page');
		}
		try {
			(new Admin_Service_PageDraft())->$method($id);
			$this->_flashMessenger->addMessage(['type' => 'success', 'message' => $message]);
		} catch (DomainException $e) {
			$this->_flashMessenger->addMessage($e->getMessage());
		} catch (Throwable $e) {
			// The transaction was rolled back: the published page and the draft are as before.
			error_log('Page draft ' . $method . ' failed: ' . get_class($e));
			$this->_flashMessenger->addMessage('MESSAGES_PAGE_DRAFT_FAILED');
		}

		return $this->_helper->redirector->gotoSimple('edit', 'page', null, ['id' => $id]);
	}

	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
		$type = (string)($values['type'] ?? $oldRow['type'] ?? '');
		$shopId = (int)($values['shopid'] ?? $oldRow['shopid'] ?? 0);
		$parentId = (int)($values['parentid'] ?? $oldRow['parentid'] ?? 0);
		$slugDb = new Admin_Model_DbTable_Slug();

		// A start page prepared as draft takes over only when it is published, so the site keeps a start page.
		if ($type === 'home' && $shopId > 0 && !empty($values['activated'] ?? $oldRow['activated'])
			&& array_intersect_key($values, array_flip(['type', 'shopid', 'activated']))) $this->releaseStartPages($slugDb, $shopId, $id);

		if (!array_intersect_key($values, array_flip(['slug', 'type', 'parentid', 'shopid']))) {
			return;
		}

		if ($type === 'home' || $shopId <= 0) {
			$slugDb->saveSlug('shops', 'page', 0, 0, $id);
			return;
		}

		$existing = $slugDb->getEntitySlug('shops', 'page', $id);
		$slug = null;

		if (array_key_exists('slug', $values) && (!$existing || (string)$values['slug'] !== (string)$existing['slug'])) {
			$slug = (string)$values['slug'];
		}

		$slugDb->saveSlug('shops', 'page', $shopId, $parentId, $id, $slug);
	}

	// A site has one start page: the previous one becomes a content page with its own public path.
	private function releaseStartPages(Admin_Model_DbTable_Slug $slugDb, int $shopId, int $id): void
	{
		$pageDb = new Admin_Model_DbTable_Page();
		foreach ($pageDb->getPagesByShopId($shopId) as $page) {
			if ($page['type'] !== 'home' || (int)$page['id'] === $id) continue;
			$pageDb->updateById((int)$page['id'], ['type' => '']);
			$slugDb->saveSlug('shops', 'page', $shopId, (int)$page['parentid'], (int)$page['id']);
		}
	}

	protected function afterDelete(int $id, array $row): void
	{
		if (empty($row['shopid'])) {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();
		$slugDb->deleteSlug('shops', 'page', (int)$row['shopid'], $id);
	}

	private function normalizeShopUrl(string $url): string
	{
		$url = trim($url);

		if ($url === '') {
			return '';
		}

		if (!preg_match('~^https?://~i', $url)) {
			$url = 'https://' . ltrim($url, '/');
		}

		return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
	}
}
