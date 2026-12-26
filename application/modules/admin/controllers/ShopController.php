<?php

class Admin_ShopController extends DEEC_Controller_AdminAction
{
	private const REDIRECT_SESSION = 'AdminLegacyRedirect';
	private const REDIRECT_SESSION_TTL = 900;

	protected string $theme = '';
	// A failed save keeps the lock until its connection ends with the request.
	private const ADDRESS_LOCK = 'dewawi_site_address';
	private bool $addressLock = false;

	protected function buildIndexView(): void
	{
		$this->buildListView([
			'viewKey' => 'shops',
			'list' => 'Admin_Model_List_Shops',
			'entity' => Admin_Model_Entity_Shop::listConfig(),
		]);
	}

	public function editAction()
	{
		$result = parent::editAction();
		// The password field always renders empty; only the state of the stored password is shown.
		if (isset($this->view->form) && $this->view->form instanceof DEEC_Form) {
			$row = $this->getDb()->getById((int)$this->_getParam('id', 0));
			DEEC_Mail_Smtp::prepareForm($this->view->form, $row['smtpstate'] ?? 'none', 'ADMIN_');
		}
		return $result;
	}

	protected function prepareEditRow(array $row): array
	{
		$this->theme = (string)($row['theme'] ?? '');
		return $row;
	}

	// A stored theme without stylesheet stays selectable, so saving other fields does not change it.
	protected function getEditForm(): array
	{
		$formData = parent::getEditForm();
		if ($this->theme !== '' && !isset(Admin_Form_Shop::themes()[$this->theme])) $formData['form']->addOptions('theme', [$this->theme => $this->theme]);
		return $formData;
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		if (array_key_exists('url', $values)) $values['url'] = $this->normalizeSiteUrl((string)$values['url']);
		if (array_key_exists('url', $values) || array_key_exists('activated', $values)) {
			// Every change of address or activation is serialized until commit and decided on the current row, so concurrent
			// saves (two activations, or a new address while another save activates the site) cannot both pass the checks.
			$adapter = Zend_Db_Table::getDefaultAdapter();
			$this->addressLock = (int)$adapter->fetchOne('SELECT GET_LOCK(?, 10)', [self::ADDRESS_LOCK]) === 1;
			if (!$this->addressLock) throw new DomainException('MESSAGES_SITE_URL_BUSY');
			$current = $adapter->fetchRow('SELECT url, activated FROM shop WHERE id = ? FOR UPDATE', [(int)$row['id']]);
			if (!$current) throw new DomainException('MESSAGES_RECORD_UNAVAILABLE');
			$row = array_replace($row, $current);
		}
		$url = (string)(array_key_exists('url', $values) ? $values['url'] : $row['url'] ?? '');
		if ($this->addressLock && !empty($values['activated'] ?? $row['activated']) && $url !== '') {
			$resolver = new DEEC_Site_Resolver();
			// An address another active site already answers would make one of the sites unreachable or take over its requests.
			if ($resolver->hasConflict($url, (int)$row['id'], (int)$row['clientid'])) throw new DomainException('MESSAGES_SITE_URL_CONFLICT');
			// The administration answers this request at its host and base path; a site there would take over its pages.
			$request = $this->getRequest();
			if ($resolver->coversAdministration($url, (string)$request->getHttpHost(), $request->getBaseUrl())) throw new DomainException('MESSAGES_SITE_URL_ADMINISTRATION');
			// The sender chooses the Host header of this request, so it only catches mistakes. The operator file names the
			// administration authoritatively; without it only the operator, who may change the installation anyway, assigns addresses.
			$addresses = DEEC_Site_Resolver::administrationAddresses();
			$operator = DEEC_SystemOperator::allowed();
			if ($addresses === null && $operator) throw new DomainException('MESSAGES_SITE_URL_ADMINISTRATION_INVALID');
			if ($addresses === null || !$addresses && !$operator) throw new DomainException('MESSAGES_SITE_URL_ADMINISTRATION_UNKNOWN');
			if ($resolver->coversAdministrationAddresses($url, $addresses)) throw new DomainException('MESSAGES_SITE_URL_ADMINISTRATION');
		}
		// The logo must be a public picture of this tenant in its header folder; otherwise the previous logo stays.
		if (array_key_exists('logo', $values)) {
			$media = Application_Service_PublicMedia::admin();
			try {
				if (!$media) throw new DomainException('MEDIA_UNAVAILABLE');
				$values['logo'] = $media->reference((string)$values['logo'], 'image', 'header');
			} catch (DomainException $e) {
				throw new DomainException('MESSAGES_MEDIA_UNAVAILABLE', 0, $e);
			}
		}
		// The icon is a public raster picture of this tenant: browsers show it in tabs and bookmarks; no SVG, which may carry script.
		if (array_key_exists('favicon', $values)) {
			$media = Application_Service_PublicMedia::admin();
			try {
				if (!$media) throw new DomainException('MEDIA_UNAVAILABLE');
				$values['favicon'] = $media->reference((string)$values['favicon'], 'image');
			} catch (DomainException $e) {
				throw new DomainException('MESSAGES_MEDIA_UNAVAILABLE', 0, $e);
			}
			if ($values['favicon'] !== '' && !preg_match('~\.(?:png|gif|webp|jpe?g)$~i', $values['favicon'])) throw new DomainException('MESSAGES_SITE_FAVICON_FORMAT');
		}
		// Only a known condition is stored; none stated is NULL.
		if (array_key_exists('feedcondition', $values)) {
			$values['feedcondition'] = trim((string)$values['feedcondition']) === '' ? null : $values['feedcondition'];
			if ($values['feedcondition'] !== null && !in_array($values['feedcondition'], Shops_Model_DbTable_Item::FEED_CONDITIONS, true)) throw new DomainException('MESSAGES_INVALID_REQUEST');
		}
		return DEEC_Mail_Smtp::values(Zend_Db_Table::getDefaultAdapter(), 'shop', $row, $values);
	}

	// An address entered without scheme is completed with https; an address that cannot serve a site is rejected.
	private function normalizeSiteUrl(string $url): ?string
	{
		$url = trim($url);
		if ($url === '') return null;
		if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) $url = 'https://' . ltrim($url, '/');
		$canonical = DEEC_Site_Context::parseCanonicalUrl($url);
		if ($canonical === null) throw new DomainException('MESSAGES_SITE_URL_INVALID');
		return $canonical['url'];
	}

	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
		$fields = array_key_exists('url', $values) ? ['url' => ['value' => (string)$values['url']]] : [];
		if (array_intersect_key($values, array_flip(['smtphost', 'smtpuser', 'smtpcredential', 'smtppass'])))
			$fields += DEEC_Mail_Smtp::saveFields($this->getDb()->getById($id)['smtpstate'], 'ADMIN_', [$this->view, 'translate']);
		if ($fields) $this->setSaveFields($fields);
	}

	protected function afterEditCommit(int $id, array $values): void
	{
		parent::afterEditCommit($id, $values);
		if ($this->addressLock) Zend_Db_Table::getDefaultAdapter()->fetchOne('SELECT RELEASE_LOCK(?)', [self::ADDRESS_LOCK]);
		$this->addressLock = false;
	}

	protected function isPublicUrlError(string $message): bool
	{
		return str_starts_with($message, 'MESSAGES_SMTP_') || str_starts_with($message, 'MESSAGES_SITE_') || $message === 'MESSAGES_MEDIA_UNAVAILABLE' || parent::isPublicUrlError($message);
	}

	protected function getCreateData(): array
	{
		return [
			'title' => $this->view->translate('ADMIN_NEW_SHOP'),
		];
	}

	protected function buildEditViewModel(int $id, array $row): array
	{
		$viewModel = parent::buildEditViewModel($id, $row);
		$redirectDb = new Admin_Model_DbTable_Slugredirect();
		$session = $this->getRedirectSession();
		$preview = null;

		if ($this->isValidRedirectPreview($session, $id)) {
			$preview = $redirectDb->previewImport($id, (array)$session->rows);
		} elseif (isset($session->token)) {
			$session->unsetAll();
		}

		$db = Zend_Db_Table::getDefaultAdapter();
		$owner = (int)$row['clientid'];
		$readiness = (new Admin_Service_ShopReadiness())->inspect($id);
		$host = array_column($readiness['checks'], 'status', 'key')['host'] ?? 'blocked';
		$canonical = DEEC_Site_Context::parseCanonicalUrl((string)$row['url']);

		return $viewModel + [
			'siteSummary' => [
				'status' => empty($row['activated']) ? 'offline' : ($host === 'ready' ? 'online' : 'unreachable'),
				'url' => $canonical ? $canonical['url'] . '/' : '',
				'pages' => $db->fetchRow('SELECT COUNT(*) AS total, COALESCE(SUM(activated = 1), 0) AS active FROM page WHERE shopid = ? AND clientid = ? AND deleted = 0', [$id, $owner]),
				'items' => (int)$db->fetchOne('SELECT COUNT(*) FROM item WHERE shopid = ? AND clientid = ? AND ' . implode(' AND ', Items_Service_Publication::where()), [$id, $owner]),
				'categories' => (int)$db->fetchOne("SELECT COUNT(*) FROM category WHERE shopid = ? AND clientid = ? AND type = 'shop' AND activated = 1 AND deleted = 0", [$id, $owner]),
			],
			'selectionUrl' => $this->view->url(['module' => 'admin', 'controller' => 'shop', 'action' => 'selection', 'id' => $id], null, true),
			'inquiryFormsUrl' => $this->view->url(['module' => 'admin', 'controller' => 'shop', 'action' => 'inquiryform', 'id' => $id], null, true),
			'inquiryForms' => Zend_Db_Table::getDefaultAdapter()->fetchAll('SELECT id, title, language FROM shopinquiryform WHERE shopid = ? AND clientid = ? AND deleted = 0 ORDER BY id', [$id, (int)$row['clientid']]),
			'shopReadiness' => $readiness,
			'siteEmails' => (new Admin_Service_ShopEmails())->overview($id),
			'legacyRedirects' => $redirectDb->getManagementRows($id),
			'legacyRedirectTargets' => $redirectDb->getTargetsByShop($id),
			'legacyRedirectCsrf' => $this->getRedirectCsrfToken($session),
			'legacyRedirectPreview' => $preview,
			'legacyRedirectPreviewToken' => $preview ? (string)$session->token : '',
		];
	}

	public function bergcoldAction() { $this->selectionAction(); }

	public function selectionAction()
	{
		$this->view->headScript()->appendFile($this->view->baseUrl().'/js/selection-publication.js?v='.substr(hash_file('sha256', dirname(__DIR__, 4).'/js/selection-publication.js'), 0, 12));
		$session = new Zend_Session_Namespace('AdminSelection');
		if(empty($session->csrf)) $session->csrf = bin2hex(random_bytes(32));
		$this->view->csrf = $session->csrf; $this->view->error = null; $this->view->notice = null;
		$id = (int)$this->_getParam('id'); $request = $this->getRequest(); $service = new Admin_Service_SelectionConfiguration();
		try {
			if(!in_array($request->getMethod(), ['GET','POST'], true)) throw new DomainException('Forbidden', 405);
			if($request->isPost() && (!is_string($request->getPost('csrf')) || !hash_equals($session->csrf, $request->getPost('csrf')))) throw new DomainException('Forbidden', 403);
			$formId = $request->isPost() ? $request->getPost('formid') : $this->_getParam('formid');
			$browse = $request->isPost() ? $request->getPost() : $request->getQuery();
			if($request->isPost()) {
				$post = $request->getPost(); $action = $post['operation'] ?? '';
				if(!in_array($action, ['browse', 'save'], true)) throw new InvalidArgumentException('SELECTION_INPUT');
				if(!is_string($post['configuration_sha256'] ?? '')) throw new InvalidArgumentException('SELECTION_INPUT');
				$this->view->configurationHash = $post['configuration_sha256'] ?? '';
				unset($post['csrf'], $post['operation'], $post['configuration_sha256'], $post['query'], $post['category'], $post['page']);
				foreach(['items','categories','parameters','output_fields'] as $name) if(isset($post[$name]) && !is_array($post[$name])) throw new InvalidArgumentException('SELECTION_INPUT');
				$post += ['enabled' => 0, 'items' => [], 'output_fields' => []]; $this->view->input = $post;
			}
			$this->view->options = $service->options($id, $formId ? (int)$formId : null, $browse, $request->isPost() ? $post['items'] : null);
			if($this->view->options['load_error']) throw new DomainException($this->view->options['load_error']);
			if($request->isPost() && $action === 'save') {
				$service->save($id, $post, $this->view->configurationHash);
				$saved = $service->options($id, (int)$formId, array_intersect_key($browse, array_flip(['query','category','page'])));
				if($saved['load_error']) throw new DomainException($saved['load_error']);
				$this->view->options = $saved;
				$this->view->notice = 'SELECTION_SAVED';
				$this->view->input = null; $this->view->configurationHash = null;
			}
		} catch(DomainException|InvalidArgumentException|RuntimeException|Zend_Db_Exception $e) {
			error_log('Product selection administration: '.$e->getMessage());
			$this->getResponse()->setHttpResponseCode(in_array($e->getCode(), [403,404,405], true) ? $e->getCode() : 409);
			$this->view->error = str_starts_with($e->getMessage(), 'SELECTION_') ? $e->getMessage() : 'SELECTION_UNAVAILABLE';
		}
	}

	// Plain text and field maintenance of the shop's inquiry forms (list, editor, one checked save).
	public function inquiryformAction()
	{
		$session = new Zend_Session_Namespace('AdminInquiryForm');
		if(empty($session->csrf)) $session->csrf = bin2hex(random_bytes(32));
		$this->view->csrf = $session->csrf; $this->view->error = null; $this->view->notice = null; $this->view->errors = []; $this->view->input = null; $this->view->editor = null; $this->view->list = null; $this->view->proposal = [];
		$id = (int)$this->_getParam('id'); $request = $this->getRequest(); $service = new Admin_Service_InquiryForms();
		$this->view->selectionUrl = $this->view->url(['module' => 'admin', 'controller' => 'shop', 'action' => 'selection', 'id' => $id], null, true);
		try {
			if(!in_array($request->getMethod(), ['GET', 'POST'], true)) throw new DomainException('Forbidden', 405);
			if($request->isPost() && (!is_string($request->getPost('csrf')) || !hash_equals($session->csrf, $request->getPost('csrf')))) throw new DomainException('Forbidden', 403);
			$formId = $request->isPost() ? $request->getPost('formid') : $this->_getParam('formid');
			if($formId !== null && (!is_string($formId) || !ctype_digit($formId))) throw new DomainException('INQUIRY_FORM_NOT_FOUND', 404);
			$this->view->list = $service->forms($id);
			if($request->isPost()) {
				$post = $request->getPost(); unset($post['csrf'], $post['formid']);
				$this->view->input = array_map(static fn($value) => is_string($value) ? $value : '', array_intersect_key($post, array_flip(['title', 'description', 'fields', 'state'])));
				try {
					if(array_key_exists('propose', $post)) {
						// An editable proposal replaces the field text in the editor; it is stored only by a later checked save.
						if($post['propose'] !== 'combine' || array_diff(array_keys($post), ['title', 'description', 'fields', 'state', 'propose']) || count(array_filter($this->view->input, 'is_string')) !== 4) throw new InvalidArgumentException('INQUIRY_FORM_INPUT');
						$proposal = Admin_Service_InquiryForms::proposal($post['fields'], (string)$service->load($id, (int)$formId)['form']['language']);
						$this->view->input['fields'] = $proposal['fields']; $this->view->proposal = $proposal['changes'];
					} else {
						$service->save($id, (int)$formId, $post);
						$this->view->notice = 'INQUIRY_FORM_SAVED'; $this->view->input = null;
					}
				} catch(Admin_Service_InquiryFormsException $e) {
					$this->getResponse()->setHttpResponseCode(422); $this->view->error = array_key_exists('propose', $post) ? 'INQUIRY_FORM_PROPOSAL_FAILED' : 'INQUIRY_FORM_INVALID'; $this->view->errors = $e->errors;
				} catch(DomainException $e) {
					if($e->getMessage() !== 'INQUIRY_FORM_STALE') throw $e;
					$this->getResponse()->setHttpResponseCode(409); $this->view->error = 'INQUIRY_FORM_STALE';
				}
			}
			if($formId) $this->view->editor = $service->load($id, (int)$formId);
		} catch(DomainException|InvalidArgumentException|RuntimeException|Zend_Db_Exception $e) {
			error_log('Inquiry form administration: '.$e->getMessage());
			$this->getResponse()->setHttpResponseCode(in_array($e->getCode(), [403, 404, 405], true) ? $e->getCode() : 409);
			$this->view->error = [403 => 'INQUIRY_FORM_FORBIDDEN', 404 => 'INQUIRY_FORM_NOT_FOUND'][$e->getCode()] ?? (str_starts_with($e->getMessage(), 'INQUIRY_FORM_') ? $e->getMessage() : 'INQUIRY_FORM_UNAVAILABLE');
			$this->view->editor = null; $this->view->input = null;
		}
	}

	public function legacyredirectAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		$shopId = (int)$this->_getParam('id', 0);
		$session = $this->getRedirectSession();

		if (!$request->isPost() || !$this->isValidRedirectCsrf($session, (string)$request->getPost('csrf_token', ''))) {
			$this->_flashMessenger->addMessage('MESSAGES_REDIRECT_CSRF_INVALID');
			return $this->redirectToShop($shopId);
		}

		$db = new Admin_Model_DbTable_Slugredirect();
		$adapter = $db->getAdapter();

		try {
			$adapter->beginTransaction();
			if ((string)$request->getPost('redirect_action', '') === 'disable') {
				$db->disablePath($shopId, (int)$request->getPost('redirect_id', 0));
				$message = 'MESSAGES_REDIRECT_DISABLED';
			} elseif ((string)$request->getPost('response_type', '') === Admin_Model_DbTable_Slugredirect::STATUS_GONE) {
				$db->saveGonePath($shopId, (string)$request->getPost('old_path', ''));
				$message = 'MESSAGES_GONE_CREATED';
			} else {
				$db->saveManualPath($shopId, (string)$request->getPost('old_path', ''), (string)$request->getPost('target_path', ''));
				$message = 'MESSAGES_REDIRECT_CREATED';
			}
			$adapter->commit();
			$this->_flashMessenger->addMessage($message);
		} catch (DomainException $e) {
			$adapter->rollBack();
			$this->_flashMessenger->addMessage($e->getMessage());
		} catch (Throwable $e) {
			$adapter->rollBack();
			throw $e;
		}

		return $this->redirectToShop($shopId);
	}

	public function legacyredirectimportAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		$shopId = (int)$this->_getParam('id', 0);
		$session = $this->getRedirectSession();

		if (!$request->isPost() || !$this->isValidRedirectCsrf($session, (string)$request->getPost('csrf_token', ''))) {
			$this->_flashMessenger->addMessage('MESSAGES_REDIRECT_CSRF_INVALID');
			return $this->redirectToShop($shopId);
		}

		$action = (string)$request->getPost('import_action', 'preview');
		$db = new Admin_Model_DbTable_Slugredirect();

		try {
			if ($action === 'cancel') {
				$session->unsetAll();
				$this->getRedirectCsrfToken($session);
			} elseif ($action === 'confirm') {
				if (!$this->isValidRedirectPreview($session, $shopId)
					|| !hash_equals((string)$session->token, (string)$request->getPost('preview_token', ''))) {
					throw new DomainException('MESSAGES_REDIRECT_IMPORT_SESSION_INVALID');
				}
				$db->importPaths($shopId, (array)$session->rows);
				$session->unsetAll();
				$this->getRedirectCsrfToken($session);
				$this->_flashMessenger->addMessage('MESSAGES_REDIRECT_IMPORT_COMPLETE');
			} else {
				$rows = $db->parseCsv($this->receiveRedirectCsv());
				$session->rows = $rows;
				$session->shopid = $shopId;
				$session->clientid = $this->getRedirectClientId();
				$session->token = bin2hex(random_bytes(24));
				$session->created = time();
			}
		} catch (DomainException $e) {
			if ($action !== 'confirm') $session->unsetAll();
			$this->getRedirectCsrfToken($session);
			$this->_flashMessenger->addMessage($e->getMessage());
		}

		return $this->redirectToShop($shopId);
	}

	protected function receiveRedirectCsv(): string
	{
		$file = $_FILES['redirect_csv'] ?? null;
		if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
			|| (int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > Admin_Model_DbTable_Slugredirect::MAX_CSV_SIZE
			|| empty($file['tmp_name']) || !is_uploaded_file((string)$file['tmp_name'])) {
			throw new DomainException('MESSAGES_REDIRECT_CSV_INVALID');
		}

		$contents = file_get_contents((string)$file['tmp_name']);
		if ($contents === false) throw new DomainException('MESSAGES_REDIRECT_CSV_INVALID');

		return $contents;
	}

	protected function isValidRedirectCsrf(Zend_Session_Namespace $session, string $token): bool
	{
		return $token !== '' && isset($session->csrf) && hash_equals((string)$session->csrf, $token);
	}

	private function getRedirectSession(): Zend_Session_Namespace
	{
		return new Zend_Session_Namespace(self::REDIRECT_SESSION);
	}

	private function getRedirectCsrfToken(Zend_Session_Namespace $session): string
	{
		if (empty($session->csrf)) $session->csrf = bin2hex(random_bytes(24));
		return (string)$session->csrf;
	}

	private function isValidRedirectPreview(Zend_Session_Namespace $session, int $shopId): bool
	{
		return isset($session->rows, $session->shopid, $session->clientid, $session->token, $session->created)
			&& (int)$session->shopid === $shopId
			&& (int)$session->clientid === $this->getRedirectClientId()
			&& time() - (int)$session->created <= self::REDIRECT_SESSION_TTL;
	}

	private function getRedirectClientId(): int
	{
		$client = Zend_Registry::get('Client');
		return (int)$client['id'];
	}

	private function redirectToShop(int $shopId)
	{
		return $this->_helper->redirector->gotoSimple('edit', 'shop', 'admin', ['id' => $shopId]);
	}

	protected function afterCreate(int $id, array $data): void
	{
		$this->createSiteStructure($id);
	}

	// A copy keeps the settings of the original and receives its own start page and menus, like a new site.
	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		$this->createSiteStructure($newId);
	}

	private function createSiteStructure(int $id): void
	{
		$pageDb = new Admin_Model_DbTable_Page();
		$pageDb->create([
			'shopid' => $id,
			'parentid' => 0,
			'type' => 'home',
			'title' => $this->view->translate('ADMIN_HOME_PAGE'),
			'ordering' => $pageDb->getNextOrdering([
				'shopid' => $id,
				'parentid' => 0,
				'type' => 'home',
			]),
			'activated' => 1,
		]);

		$menuDb = new Admin_Model_DbTable_Menu();

		foreach ([
			'header' => 'ADMIN_HEADER_MENU',
			'header-actions' => 'ADMIN_HEADER_ACTIONS_MENU',
			'footer' => 'ADMIN_FOOTER_MENU',
		] as $position => $title) {
			$menuDb->create([
				'shopid' => $id,
				'title' => $this->view->translate($title),
				'position' => $position,
				'ordering' => $menuDb->getNextOrdering([
					'shopid' => $id,
					'position' => $position,
				]),
				'activated' => 1,
			]);
		}
	}
}
