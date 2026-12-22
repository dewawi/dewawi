<?php

abstract class DEEC_Controller_Action extends Zend_Controller_Action
{
	protected $_date = null;
	protected $_user = null;
	protected $_flashMessenger = null;
	protected array $_saveCalculation = [];
	protected array $_saveFields = [];
	protected bool $_reloadPositions = false;
	protected ?DEEC_List $exportList = null;

	public function init()
	{
		$params = $this->_getAllParams();

		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_flashMessenger = $this->_helper->getHelper('FlashMessenger');

		$this->view->id = isset($params['id']) ? (int)$params['id'] : 0;
		$this->view->action = $params['action'] ?? '';
		$this->view->contextAction = $params['context_action'] ?? ($params['action'] ?? '');
		$this->view->controller = $params['controller'] ?? '';
		$this->view->module = $params['module'] ?? '';
		$this->view->client = Zend_Registry::get('Client');
		$this->view->user = $this->_user;
		$this->view->mainmenu = $this->_helper->MainMenu->getMainMenu();
		$this->view->permissions = $this->getCurrentPermissions();

		if ($this->view->id && $this->getRequest()->getActionName() !== 'delete' && $this->shouldPrepareAttachmentDirectory()) {
			$this->view->dirwritable = $this->_helper->Directory->isWritable(
				$this->view->id,
				'attachment',
				$this->_flashMessenger
			);
		}
	}

	protected function shouldPrepareAttachmentDirectory(): bool
	{
		return true;
	}

	public function indexAction()
	{
		if ($this->getRequest()->isPost()) {
			$this->disableLayout();
		}

		method_exists($this, 'buildIndexView') ? $this->buildIndexView() : throw new Zend_Controller_Action_Exception('Page not found', 404);
	}

	public function searchAction()
	{
		$this->_helper->viewRenderer->setRender('index');
		$this->disableLayout();

		if ($this->_getParam('parent', '') !== '') {
			$this->getRequest()->setParam('context_action', 'select');
		}

		$this->buildIndexView();
	}

	public function exportAction()
	{
		$this->disableView();
		$this->buildIndexView();

		if(!$this->exportList) throw new RuntimeException('No list available for CSV export.');

		$stream = fopen('php://temp', 'w+');
		if($stream === false) throw new RuntimeException('Unable to create CSV stream.');

		try {
			$this->exportList->writeCsv($stream);
			rewind($stream);
			$csv = stream_get_contents($stream);
		} finally {
			fclose($stream);
		}

		if($csv === false) throw new RuntimeException('Unable to read CSV stream.');

		$filename = $this->getRequest()->getModuleName().'-'.$this->getRequest()->getControllerName().'-'.date('Ymd-His').'.csv';

		$response = $this->getResponse();
		$response->setHeader('Content-Type', 'text/csv; charset=UTF-8', true);
		$response->setHeader('Content-Disposition', 'attachment; filename="'.$filename.'"', true);
		$response->setHeader('Cache-Control', 'private, no-store', true);
		$response->setHeader('X-Content-Type-Options', 'nosniff', true);
		$response->setBody($csv);
	}

	public function selectAction()
	{
		$this->_helper->getHelper('layout')->setLayout('plain');
		$this->_helper->viewRenderer->setRender('index');

		$this->buildIndexView();
	}

	public function addAction()
	{
		$db = $this->getDb();
		$adapter = $db->getAdapter();

		try {
			$adapter->beginTransaction();

			$data = $this->getCreateData();
			$data = $this->beforeCreate($data);

			$id = $db->create($data);

			$this->afterCreate($id, $data);

			$adapter->commit();
		} catch (Exception $e) {
			$adapter->rollBack();
			throw $e;
		}

		return $this->_helper->redirector->gotoSimple(
			'edit',
			$this->getRequest()->getControllerName(),
			null,
			['id' => $id]
		);
	}

	protected function getCreateData(): array
	{
		return [];
	}

	protected function beforeCreate(array $data): array
	{
		return $data;
	}

	protected function afterCreate(int $id, array $data): void
	{
	}

	public function editAction()
	{
		$request = $this->getRequest();
		$id = (int)$this->_getParam('id', 0);
		$isAjax = $request->isXmlHttpRequest();

		$db = $this->getDb();
		$row = $db->getById($id);

		if (!$row) {
			if ($isAjax) {
				$this->disableView();

				return $this->_helper->json([
					'ok' => false,
					'message' => 'not_found',
				]);
			}

			$this->_flashMessenger->addMessage($this->getNotFoundMessage());
			return $this->_helper->redirector->gotoSimple('index', $this->getRequest()->getControllerName());
		}

		$beforeEditResult = $this->beforeEdit((array)$row);

		if ($beforeEditResult !== null) {
			return $beforeEditResult;
		}

		$row = $this->prepareEditRow((array)$row);

		$lock = $this->_helper->Access->lock($id, $this->_user['id'], $row['locked'] ?? 0, $row['lockedtime'] ?? null, $db);
		if (is_array($lock) && empty($lock['ok'])) return $this->_helper->json($lock);

		$formData = $this->getEditForm();
		$form = $formData['form'];
		$options = $formData['options'];
		$toolbar = $this->getEditToolbar();

		if($toolbar && $toolbar->getElement('state')) {
			$toolbar->setValue('state', (string)($row['state'] ?? 100));
		}

		if ($request->isPost()) {
			if ($isAjax) {
				return $this->handleEditAjaxSave($form, $db, $id, $row);
			}

			$post = (array)$request->getPost();

			if (!$form->isValid($post)) {
				$form->setValues($post);
			} else {
				$values = $form->getFilteredValues();

				$adapter = $db->getAdapter();
				$saveFailed = false;

				try {
					$adapter->beginTransaction();

					$values = $this->beforeEditSave($values, $row);
					$splitValues = $this->splitEditValues($values);

					if (!empty($splitValues['main'])) {
						$db->updateById($id, $splitValues['main']);
					}

					$this->afterEditSave($id, $values, $row);

					$adapter->commit();
				} catch (Exception $e) {
					$adapter->rollBack();

					if (!($e instanceof DomainException) || !$this->isPublicUrlError($e->getMessage())) {
						throw $e;
					}

					$saveFailed = true;
					$form->setValues($post);
					$this->_flashMessenger->addMessage($e->getMessage());
				}

				if (!$saveFailed) {
					$this->afterEditCommit($id, $values);
					if (!$db->getById($id)) return $this->sendUnavailableAfterSave($id, $values, $row);
					$this->_flashMessenger->addMessage('MESSAGES_SAVED');

					return $this->_helper->redirector->gotoSimple(
						'edit',
						$this->getRequest()->getControllerName(),
						null,
						['id' => $id]
					);
				}
			}
		} else {
			$locale = Zend_Registry::get('Zend_Locale');
			$form->setValues(DEEC_Display::rowToFormValues($form, $row, $locale));

			$this->_helper->MultiEntityLoader->populate(
				$form,
				$id,
				$this->getRequest()->getModuleName(),
				$this->getRequest()->getControllerName()
			);
		}

		$vm = $this->buildEditViewModel($id, (array)$row);

		$this->view->assign(array_merge($vm, [
			'id' => $id,
			'form' => $form,
			'toolbar' => $toolbar,
			'options' => $options,
			'activeTab' => $request->getCookie('tab', null),
		]));

		$this->assignMessages();
	}

	protected function getDb(): DEEC_Model_DbTable_Entity
	{
		$class = $this->getDbTableClass();

		if (!class_exists($class)) {
			throw new RuntimeException('DB class not found: ' . $class);
		}

		$db = new $class();

		if (!$db instanceof DEEC_Model_DbTable_Entity) {
			throw new RuntimeException($class . ' must extend DEEC_Model_DbTable_Entity');
		}

		return $db;
	}

	protected function disableView(): void
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->layout->disableLayout();
	}

	protected function disableLayout(): void
	{
		$this->_helper->layout->disableLayout();
	}

	protected function getEditForm(): array
	{
		$formClass = $this->getFormClass();

		$form = new $formClass();
		$options = $this->_helper->Options->applyFormOptions($form);

		return [
			'form' => $form,
			'options' => $options,
		];
	}

	protected function buildEditViewModel(int $id, array $row): array
	{
		$service = $this->getEditViewModelService();

		if (!$service) {
			return [];
		}

		return $service->build(
			$id,
			(array)$this->_user,
			$row,
			$this->getEntityContext($row)
		);
	}

	protected function getEntityContext(array $row): array
	{
		return [
			'module' => $this->getRequest()->getModuleName(),
			'controller' => $this->getRequest()->getControllerName(),
		];
	}

	protected function prepareEditRow(array $row): array
	{
		return $row;
	}

	protected function beforeEdit(array $row)
	{
		return null;
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		return $values;
	}

	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
	}

	// After the commit of a full or partial save.
	protected function afterEditCommit(int $id, array $values): void
	{
	}

	/**
	 * Answer to a committed save after which the record is no longer available in this tenant: by default as not found
	 * (deleted meanwhile); a controller whose save can move a record to another tenant answers for that.
	 */
	protected function sendUnavailableAfterSave(int $id, array $values, array $row)
	{
		if ($this->getRequest()->isXmlHttpRequest()) return $this->_helper->json(['ok' => false, 'message' => 'not_found']);
		$this->_flashMessenger->addMessage($this->getNotFoundMessage());
		return $this->_helper->redirector->gotoSimple('index', $this->getRequest()->getControllerName());
	}

	protected function setSaveCalculation(array $calculation): void
	{
		$this->_saveCalculation = $calculation;
	}

	// Field updates for the edit form after a save, per field name: 'value' and/or 'description' (see applySaveResponse).
	protected function setSaveFields(array $fields): void
	{
		$this->_saveFields = $fields;
	}

	protected function reloadPositionsAfterSave(): void
	{
		$this->_reloadPositions = true;
	}

	protected function sendSaveResponse(?int $id = null, array $values = [], array $display = [])
	{
		return $this->_helper->json([
			'ok' => true,
			'id' => $id,
			'values' => $values,
			'display' => $display,
			'calculation' => $this->_saveCalculation,
			'reloadPositions' => $this->_reloadPositions,
			'fields' => $this->_saveFields,
		]);
	}

	protected function handleEditAjaxSave(DEEC_Form $form, DEEC_Model_DbTable_Entity $db, int $id, array $row)
	{
		$this->disableView();

		$post = (array)$this->getRequest()->getPost();

		if (!$form->isValidPartial($post)) {
			return $this->_helper->json([
				'ok' => false,
				'errors' => $this->toErrorMessages($form->getErrors(), $form),
			]);
		}

		$values = $form->getFilteredValuesPartial($post);

		$adapter = $db->getAdapter();

		try {
			$adapter->beginTransaction();

			$values = $this->beforeEditSave($values, $row);
			$splitValues = $this->splitEditValues($values);
			$mainValues = $splitValues['main'];
			$externalValues = $splitValues['external'];

			if (!empty($mainValues)) {
				$db->updateById($id, $mainValues);
			}

			$this->afterEditSave($id, $values, $row);

			$adapter->commit();
		} catch (Exception $e) {
			$adapter->rollBack();

			error_log((string)$e);
			$message = $e instanceof DomainException && $this->isPublicUrlError($e->getMessage())
				? $e->getMessage()
				: 'save_failed';
			return $this->_helper->json([
				'ok' => false,
				'message' => $message,
			]);
		}

		$this->afterEditCommit($id, $values);
		$newRow = $db->getById($id);
		if (!$newRow) return $this->sendUnavailableAfterSave($id, $values, $row);
		$changedFields = array_keys($values);

		return $this->sendSaveResponse(
			$id,
			array_intersect_key($newRow, array_flip($changedFields)),
			DEEC_Display::fromRow($form, $newRow, $changedFields)
		);
	}

	protected function isPublicUrlError(string $message): bool
	{
		return str_starts_with($message, 'MESSAGES_SLUG_')
			|| str_starts_with($message, 'MESSAGES_REDIRECT_');
	}

	protected function getCurrentPermissions(): array
	{
		$permission = new DEEC_Permission(
			(array)$this->_user
		);

		$request = $this->getRequest();
		$module = $request->getModuleName();
		$controller = $permission->resolveController($request);

		return [
			'add' => $permission->hasPermission($module, $controller, 'add'),
			'edit' => $permission->hasPermission($module, $controller, 'edit'),
			'view' => $permission->hasPermission($module, $controller, 'view'),
			'delete' => $permission->hasPermission($module, $controller, 'delete'),
		];
	}

	protected function getExternalSaveFields(): array
	{
		return ['slug'];
	}

	protected function splitEditValues(array $values): array
	{
		$externalFields = array_flip($this->getExternalSaveFields());

		return [
			'main' => array_diff_key($values, $externalFields),
			'external' => array_intersect_key($values, $externalFields),
		];
	}

	protected function getModuleClassPrefix(): string
	{
		return DEEC_Util::moduleClassPrefix(
			$this->getRequest()->getModuleName()
		);
	}

	protected function getControllerClassName(): string
	{
		return DEEC_Util::camelize(
			$this->getRequest()->getControllerName()
		);
	}

	protected function getControllerViewKey(): string
	{
		return $this->getRequest()->getControllerName();
	}

	protected function getToolbarClass(): string
	{
		return $this->getModuleClassPrefix() . '_Form_Toolbar';
	}

	protected function getToolbarInlineClass(): string
	{
		return $this->getModuleClassPrefix() . '_Form_ToolbarInline';
	}

	protected function getDbTableClass(): string
	{
		return DEEC_Util::dbTableClassFromModuleController(
			$this->getRequest()->getModuleName(),
			$this->getRequest()->getControllerName()
		);
	}

	protected function getFormClass(): string
	{
		return DEEC_Util::formClassFromModuleController(
			$this->getRequest()->getModuleName(),
			$this->getRequest()->getControllerName()
		);
	}

	protected function getEditToolbar()
	{
		$class = $this->getToolbarClass();

		if(!class_exists($class)) {
			return null;
		}

		$toolbar = new $class();
		$this->_helper->Options->applyFormOptions($toolbar);

		return $toolbar;
	}

	protected function getEditViewModelService()
	{
		$class = $this->getEditViewModelServiceClass();

		if ($class && class_exists($class)) {
			return new $class();
		}

		$class = $this->getModuleClassPrefix() . '_Service_' . $this->getControllerClassName() . 'EditViewModel';

		if (class_exists($class)) {
			return new $class();
		}

		$class = $this->getModuleClassPrefix() . '_Service_EditViewModel';

		if (class_exists($class)) {
			return new $class();
		}

		if (class_exists('DEEC_Service_EditViewModel')) {
			return new DEEC_Service_EditViewModel();
		}

		return null;
	}

	protected function getEditViewModelServiceClass(): ?string
	{
		return null;
	}

	protected function getNotFoundMessage(): string
	{
		return Zend_Registry::get('DEEC_Translate')->has($key = 'MESSAGES_' . strtoupper($this->getRequest()->getControllerName()) . '_NOT_FOUND') ? $key : 'MESSAGES_RECORD_NOT_FOUND';
	}

	protected function loadRow(int $id): ?array
	{
		$row = $this->getDb()->getById($id);

		return $row ? (array)$row : null;
	}

	protected function requireRow(int $id): array
	{
		$row = $this->loadRow($id);

		if ($row) {
			return (array)$row;
		}

		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->disableView();

			$this->_helper->json([
				'ok' => false,
				'message' => 'not_found',
			]);
		}

		$this->_flashMessenger->addMessage($this->getNotFoundMessage());

		$this->_helper->redirector->gotoSimple(
			'index',
			$this->getRequest()->getControllerName()
		);

		exit;
	}

	public function getAction()
	{
		$this->disableView();

		$elementName = (string)$this->_getParam('element', '');

		if ($elementName !== '') {
			return $this->getElementOptions($elementName);
		}

		$parentId = (int)$this->_getParam('parentid', 0);

		if ($parentId > 0) {
			return $this->getRowsByParentId($parentId);
		}

		$id = (int)$this->_getParam('id', 0);

		if ($id > 0) {
			return $this->getRowData($id);
		}

		return $this->_helper->json([
			'ok' => false,
			'message' => 'missing_parameter',
		]);
	}

	public function viewAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$row = $this->requireRow($id);

		$this->beforeView($row);

		$form = $this->buildViewForm($row);

		$assign = [
			$this->getControllerViewKey() => $row,
			'state' => (int)($row['state'] ?? 0),
			'form' => $form,
			'toolbar' => $this->getEditToolbar(),
			'messages' => $this->_flashMessenger->getMessages(),
		];

		$assign = array_merge($assign, $this->getViewAssigns($row, $form));

		$this->view->assign($assign);

		$this->afterView($row, $form);
	}

	protected function beforeView(array $row): void
	{
	}

	protected function afterView(array $row, $form): void
	{
	}

	protected function buildViewForm(array $row)
	{
		$formData = $this->getEditForm();
		$form = $formData['form'];

		$form->setValues(
			DEEC_Display::rowToFormValues(
				$form,
				$row,
				Zend_Registry::get('Zend_Locale')
			)
		);

		$form->setMode('readonly');

		return $form;
	}

	protected function getViewAssigns(array $row, $form): array
	{
		return [];
	}

	protected function getElementOptions(string $elementName)
	{
		$formClass = $this->getToolbarClass();

		if (!class_exists($formClass)) {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'toolbar_not_found',
			]);
		}

		$form = new $formClass();
		$el = $form->getElement($elementName);

		if (!$el) {
			return $this->_helper->json([
				'ok' => false,
				'message' => $this->view->translate('MESSAGES_ELEMENT_DOES_NOT_EXISTS'),
			]);
		}

		return $this->_helper->json($el['options'] ?? []);
	}

	protected function getRowData(int $id)
	{
		$row = $this->loadRow($id);

		if (!$row) {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'not_found',
			]);
		}

		return $this->_helper->json([
			'ok' => true,
			'item' => $row,
		]);
	}

	protected function getRowsByParentId(int $parentId)
	{
		$db = $this->getDb();

		if (!method_exists($db, 'getByParentId')) {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'method_not_found',
			]);
		}

		$parentModule = (string)$this->_getParam('parent_module', $this->getRequest()->getModuleName());
		$parentController = (string)$this->_getParam('parent_controller', $this->getRequest()->getControllerName());

		$items = $db->getByParentId($parentId, $parentModule, $parentController);

		return $this->_helper->json([
			'ok' => true,
			'items' => $items,
		]);
	}

	protected function saveFormAjax(DEEC_Form $form, DEEC_Model_DbTable_Entity $db, int $id): array
	{
		$service = new DEEC_Service_FormSaveService();

		return $service->save(
			$form,
			$db,
			$id,
			(array)$this->getRequest()->getPost(),
			true
		);
	}

	public function copyAction()
	{
		$this->disableView();

		$id = (int)$this->_getParam('id', 0);

		if ($id <= 0) {
			return $this->_helper->json([
				'ok' => false,
				'message' => $this->getNotFoundMessage(),
			]);
		}

		$db = $this->getDb();
		$row = $this->loadRow($id);

		if (!$row) {
			return $this->_helper->json([
				'ok' => false,
				'message' => $this->getNotFoundMessage(),
			]);
		}

		$adapter = $db->getAdapter();

		try {
			$adapter->beginTransaction();
			$this->beforeCopy($id);

			$newId = $db->copyById($id);
			$newRow = $db->getById($newId);

			$this->afterCopy($id, $newId, (array)$row, $newRow ? (array)$newRow : []);

			$adapter->commit();
		} catch (Throwable $e) {
			$adapter->rollBack();
			throw $e;
		}

		return $this->_helper->json([
			'ok' => true,
			'id' => $newId,
			'message' => 'MESSAGES_SUCCESFULLY_COPIED',
		]);
	}

	protected function beforeCopy(int $id): void
	{
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
	}

	public static function getDeleteTargets(): array
	{
		return [
			'default' => ['comment'],
			'contacts' => ['contact', 'inquiry', 'address', 'phone', 'email', 'internet', 'bankaccount', 'contactperson', 'tag'],
			'items' => ['item', 'tag', 'itemlist', 'ledger', 'stockplanning', 'pricerule'],
			'sales' => ['quote', 'salesorder', 'deliveryorder', 'invoice', 'creditnote', 'reminder'],
			'purchases' => ['quoterequest', 'purchaseorder'],
			'processes' => ['process'],
			'tasks' => ['task'],
			'campaigns' => ['campaign'],
			'admin' => ['country', 'uom', 'deliverytime', 'manufacturer', 'brand', 'warehouse', 'shippingmethod',
				'category', 'menu', 'menuitem', 'page', 'pageblock', 'pagedraftblock', 'tag', 'slide', 'user',
				'currency', 'footer', 'paymentmethod', 'permission', 'shop', 'slug', 'taxrate', 'template'],
		];
	}

	public function deleteAction()
	{
		$this->disableView();
		$result = ['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_CANNOT_BE_DELETED'];
		$request = $this->getRequest();
		if (!$request->isPost()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			return $this->sendDeleteResponse(array_replace($result, ['message' => 'MESSAGES_INVALID_REQUEST']));
		}
		if (!(new DEEC_Permission((array)$this->_user))->hasDeletePermission($request)) {
			$this->getResponse()->setHttpResponseCode(403);
			return $this->sendDeleteResponse(array_replace($result, ['message' => 'MESSAGES_ACCESS_DENIED']));
		}
		if (!in_array($request->getControllerName(), self::getDeleteTargets()[$request->getModuleName()] ?? [], true)) {
			$this->getResponse()->setHttpResponseCode(404);
			return $this->sendDeleteResponse($result);
		}
		try {
			$ids = $this->getDeleteIds();
			if (!$ids) throw new InvalidArgumentException('Empty deletion selection');
		} catch (InvalidArgumentException $exception) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->sendDeleteResponse(array_replace($result, ['message' => 'MESSAGES_INVALID_REQUEST']));
		}

		if ($this->isDeleteJsonRequest()) {
			$result = $this->deleteRows($ids);
		} else {
			// Preserve the committed per-record results of legacy form submissions.
			$result['ok'] = true;
			unset($result['message']);
			foreach ($ids as $id) {
				$single = $this->deleteRows([$id]);
				$result['ok'] = $result['ok'] && $single['ok'];
				foreach (['deletedIds', 'blockedIds'] as $key) $result[$key] = array_merge($result[$key], $single[$key]);
				$result['blockedReasons'] += $single['blockedReasons'];
				if (isset($single['message'])) $result['message'] = $single['message'];
				if ($this->getResponse()->getHttpResponseCode() >= 400) break;
			}
		}
		$result['message'] = $result['message'] ?? ($result['ok'] ? 'MESSAGES_SUCCESFULLY_DELETED' : 'MESSAGES_CANNOT_BE_DELETED');
		return $this->sendDeleteResponse($result);
	}

	protected function deleteRows(array $ids): array
	{
		$result = ['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => []];
		$started = false;
		try {
			$db = $this->getDb();
			$adapter = $db->getAdapter();
			$adapter->beginTransaction();
			$started = true;
			$this->beforeDeleteTransaction();
			$lockIds = $ids;
			sort($lockIds, SORT_NUMERIC);
			$rows = [];
			foreach ($lockIds as $id) $rows[$id] = $db->getByIdForUpdate($id);
			foreach ($rows as $row) if ($row) $this->assertDeleteRowAccess($row);

			foreach ($ids as $id) {
				$row = $rows[$id];
				$reason = $row ? $this->getDeleteBlockReason($row) : $this->getNotFoundMessage();
				if ($reason !== null) {
					$result['blockedIds'][] = $id;
					$result['blockedReasons'][$id] = $reason;
					continue;
				}
				$this->beforeDelete($id, $row);
				$db->deleteById($id);
				$ordering = $db->getOrderingField();
				if ($ordering !== null && array_key_exists($ordering, $row)) $db->normalizeOrderingByRow($row);
				$this->afterDelete($id, $row);
				$result['deletedIds'][] = $id;
			}
			$adapter->commit();
			$result['ok'] = !$result['blockedIds'];
			return $result;
		} catch (Throwable $exception) {
			if ($started) {
				try { $adapter->rollBack(); }
				catch (Throwable $rollbackException) { error_log('Entity deletion rollback failed: ' . get_class($rollbackException)); }
			}
			if ($exception instanceof DomainException && $exception->getCode() === 403) {
				$this->getResponse()->setHttpResponseCode(403);
				return ['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_ACCESS_DENIED'];
			}
			error_log('Entity deletion failed: ' . get_class($exception));
			$this->getResponse()->setHttpResponseCode(500);
			return ['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => []];
		}
	}

	protected function beforeDeleteTransaction(): void
	{
	}

	protected function assertDeleteRowAccess(array $row): void
	{
	}

	protected function getDeleteBlockReason(array $row): ?string
	{
		$request = $this->getRequest();
		if (DEEC_Permission::isDocumentReadonly($request->getModuleName(), $request->getControllerName(), $row)) return 'MESSAGES_DOCUMENT_READONLY';
		if ($this->_helper->Access->isLocked($row['locked'] ?? 0, $row['lockedtime'] ?? null, $this->_user['id'])) return $this->getDeleteNotAllowedMessage();
		if (!$this->canDeleteRow($row)) {
			$db = $this->getDb();
			return (method_exists($db, 'getDeleteBlockReason') ? $db->getDeleteBlockReason($row) : null) ?? $this->getDeleteNotAllowedMessage();
		}
		$db = $this->getDb();
		if (array_key_exists($db->getParentField(), $row) && $db->hasChildren((int)$row['id'], $row)) return $this->getDeleteHasChildrenMessage();
		return null;
	}

	protected function isDeleteJsonRequest(): bool
	{
		return (bool)$this->_getParam('_delete_json', false) || $this->getRequest()->isXmlHttpRequest() || stripos((string)$this->getRequest()->getHeader('Content-Type'), 'application/json') === 0;
	}

	protected function sendDeleteResponse(array $result)
	{
		foreach (array_unique($result['blockedReasons']) as $message) $this->_flashMessenger->addMessage($message);
		if ($result['deletedIds']) $this->_flashMessenger->addMessage('MESSAGES_SUCCESFULLY_DELETED');
		elseif (!$result['blockedReasons']) $this->_flashMessenger->addMessage($result['message']);
		if ($this->isDeleteJsonRequest() || $this->getResponse()->getHttpResponseCode() >= 400) {
			if ($result['ok'] && count($result['deletedIds']) === 1) $result['id'] = $result['deletedIds'][0];
			return $this->_helper->json($result);
		}
		return $this->_helper->redirector->gotoSimple('index', $this->getRequest()->getControllerName());
	}

	protected function canDeleteRow(array $row): bool
	{
		return $this->getDb()->canDelete($row);
	}

	protected function beforeDelete(int $id, array $row): void
	{
	}

	protected function afterDelete(int $id, array $row): void
	{
	}

	protected function getDeleteNotAllowedMessage(): string
	{
		return 'MESSAGES_' . strtoupper($this->getRequest()->getControllerName()) . '_CANNOT_BE_DELETED';
	}

	protected function getDeleteHasChildrenMessage(): string
	{
		return 'MESSAGES_' . strtoupper($this->getRequest()->getControllerName()) . '_CANNOT_BE_DELETED_HAS_CHILDS';
	}

	protected function getDeleteIds(): array
	{
		$request = $this->getRequest();
		if ($this->_getParam('_delete_json', false)) {
			$input = $this->_getParam('ids', []);
		} elseif (stripos((string)$request->getHeader('Content-Type'), 'application/json') === 0) {
			$data = json_decode($request->getRawBody(), true);
			if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) throw new InvalidArgumentException('Invalid deletion JSON');
			$input = $data['ids'] ?? $data['selected'] ?? $data['id'] ?? [];
		} else {
			$input = $this->_getParam('ids', $this->_getParam('selected', $this->_getParam('id', [])));
		}
		return self::normalizeDeleteIds($input);
	}

	public static function normalizeDeleteIds($input): array
	{
		$ids = [];
		foreach (is_array($input) ? $input : [$input] as $value) {
			if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string)$value)
				|| filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) throw new InvalidArgumentException('Invalid deletion ID');
			$ids[] = (int)$value;
		}
		return array_values(array_unique($ids));
	}

	public function sortAction()
	{
		$this->disableView();

		if (!$this->getRequest()->isXmlHttpRequest() || !$this->getRequest()->isPost()) {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'invalid_request',
			]);
		}

		$id = (int)$this->_getParam('id', 0);
		$direction = (string)$this->_getParam('direction', $this->_getParam('ordering', ''));

		$db = $this->getDb();

		if (!$db->moveOrdering($id, $direction)) {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'not_sorted',
			]);
		}

		return $this->_helper->json([
			'ok' => true,
		]);
	}

	public function cancelAction()
	{
		$this->disableView();

		if(!$this->getRequest()->isPost()) {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'MESSAGES_INVALID_REQUEST',
			]);
		}

		$id = (int)$this->_getParam('id', 0);
		$row = $this->requireRow($id);

		if((int)($row['state'] ?? 0) === 106) {
			return $this->_helper->json([
				'ok' => true,
				'message' => 'MESSAGES_ALREADY_CANCELLED',
			]);
		}

		$db = $this->getDb();
		$db->setState($id, $this->getCancelledState());

		return $this->_helper->json([
			'ok' => true,
			'id' => $id,
			'state' => $this->getCancelledState(),
			'message' => 'MESSAGES_SUCCESFULLY_CANCELLED',
		]);
	}

	protected function getCancelledState(): int
	{
		return 106;
	}

	public function pinAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$this->disableView();
		$this->_helper->Pin->toggle($id);
	}

	public function lockAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$result = $this->_helper->Access->lock($id, $this->_user['id'], null, null, $this->getDb());

		if (is_array($result)) {
			return $this->_helper->json($result);
		}
	}

	public function unlockAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$result = $this->_helper->Access->unlock($id, $this->getDb());

		if (is_array($result)) {
			return $this->_helper->json($result);
		}
	}

	public function keepaliveAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$this->disableView();
		$this->_helper->Access->keepalive($id, $this->getDb());
	}

	public function validateAction()
	{
		$this->disableView();
		$this->_helper->Validate();
	}

	protected function buildListView(array $config): DEEC_List
	{
		$toolbarClass = $config['toolbar'] ?? $this->getToolbarClass();
		$toolbarInlineClass = $config['toolbarInline'] ?? $this->getToolbarInlineClass();

		$toolbar = new $toolbarClass();
		$toolbarInline = new $toolbarInlineClass();

		$options = $this->_helper->Options->getOptions($toolbar);
		$params = $this->_helper->Params->getParams($toolbar, $options);
		$params['_export'] = $this->getRequest()->getActionName() === 'export';
		$list = new $config['list']();
		$exportable = $config['exportable'] ?? isset($config['entity']);

		if($exportable && $this->getRequest()->getActionName() === 'index') {
			$toolbar->addElement([
				'name' => 'export',
				'type' => 'button',
				'label' => 'TOOLBAR_EXPORT',
				'toolbar' => 'actions',
				'wrap' => false,
				'attribs' => ['class' => 'export'],
			]);
		}

		if($params['_export'] && !$exportable) throw new RuntimeException('CSV export is not available for this list.');

		if (isset($config['entity'])) {
			$listQuery = new DEEC_List_Query();
			$result = $listQuery->fetch($params, $options, $config['entity']);
			$params = $listQuery->getAppliedParams();
		} else {
			$result = call_user_func($config['items'], $params, $options);
		}

		$records = null;

		if (is_array($result) && array_key_exists(0, $result) && array_key_exists(1, $result)) {
			$items = $result[0];
			$records = (int)$result[1];

			if(isset($result[2]) && is_array($result[2])) {
				$params = $result[2];
			}
		} else {
			$items = $result;
		}

		if(!$params['_export']) $this->assignPagination($params, $records, $items, $toolbar);

		$contextAction = $this->_getParam('context_action', $this->getRequest()->getActionName());

		$list->configure([
			'items' => $items,
			'options' => $options,
			'pagination' => (array)($this->view->pagination ?? []),
			'listFooter' => $config['listFooter'] ?? true,
			'view' => $this->view,
			'module' => $this->getRequest()->getModuleName(),
			'controller' => $this->getRequest()->getControllerName(),
			'toolbar' => $toolbar,
			'toolbarInline' => $toolbarInline,
			'selectable' => $config['selectable'] ?? true,
			'context' => [
				'user' => $this->_user,
				'action' => $contextAction,
				'parent' => $this->_getParam('parent', null),
				'setid' => (int)$this->_getParam('setid', 0),
			],
		]);

		if($this->shouldBuildListSummary($list, $params, $config)) {
			$list->setSummary(
				$this->buildListSummary(
					$list,
					$params,
					$options,
					$config['entity']
				)
			);
		}

		$this->view->{$config['viewKey']} = $list;
		$this->view->{$config['viewKey'] . 'Items'} = $items;
		$this->view->contextAction = $contextAction;
		$this->view->options = $options;
		$this->view->toolbar = $toolbar;
		$this->view->toolbarInline = $toolbarInline;

		$this->assignMessages();

		if($params['_export']) $this->exportList = $list;

		return $list;
	}

	protected function shouldBuildListSummary(DEEC_List $list, array $params, array $config): bool
	{
		return empty($params['_export'])
			&& isset($config['entity'])
			&& $list->getSummaryColumn() !== null;
	}

	protected function buildListSummary(
		DEEC_List $list,
		array $params,
		array $options,
		array $config
	): array {
		$column = $list->getSummaryColumn();

		if(!$column) {
			return [];
		}

		$field = (string)(
			$column['summary']['field']
			?? $column['field']
			?? $column['name']
			?? ''
		);

		if(!preg_match('/^[a-zA-Z0-9_]+$/D', $field)) {
			throw new InvalidArgumentException('Invalid summary field.');
		}

		$expression = $this->getListSummaryExpression($field, $config);
		$currencyField = $column['summary']['currency_field'] ?? null;
		$query = new DEEC_List_Query();
		$baseParams = $this->getListSummaryBaseParams($params, $config);
		$total = $this->fetchListSummary(
			$query,
			$baseParams,
			$options,
			$config,
			$expression,
			$currencyField
		);

		$hasFilters = $this->hasListSummaryFilters($params, $config);
		$filtered = $hasFilters
			? $this->fetchListSummary(
				$query,
				$params,
				$options,
				$config,
				$expression,
				$currencyField
			)
			: $total;

		$total = $this->normalizeListSummaryValues($total);
		$filtered = $this->normalizeListSummaryValues($filtered, array_keys($total));
		$page = $this->normalizeListSummaryValues(
			$list->getPageSummary($column),
			array_keys($filtered)
		);

		$summary = ['total' => $total];

		if(!$this->sameListSummaryValues($filtered, $total)) {
			$summary['filtered'] = $filtered;
		}

		if(
			(int)($list->getPagination()['pages'] ?? 1) > 1
			&& !$this->sameListSummaryValues($page, $filtered)
		) {
			$summary['page'] = $page;
		}

		return $summary;
	}

	protected function getListSummaryExpression(string $field, array $config): Zend_Db_Expr
	{
		$columns = $config['columns'] ?? [];

		if(isset($columns[$field])) {
			$expression = $columns[$field];

			if($expression instanceof Zend_Db_Expr) {
				return $expression;
			}

			if(is_string($expression) && trim($expression) !== '') {
				return new Zend_Db_Expr($expression);
			}
		}

		return new Zend_Db_Expr($config['alias'] . '.' . $field);
	}

	protected function fetchListSummary(
		DEEC_List_Query $query,
		array $params,
		array $options,
		array $config,
		Zend_Db_Expr $expression,
		$currencyField
	): array {
		if($currencyField === null || $currencyField === '') {
			return ['' => $query->sum($params, $options, $config, $expression)];
		}

		if(!preg_match('/^[a-zA-Z0-9_]+$/D', (string)$currencyField)) {
			throw new InvalidArgumentException('Invalid summary currency field.');
		}

		return $query->sumBy(
			$params,
			$options,
			$config,
			$expression,
			$config['alias'] . '.' . $currencyField
		);
	}

	protected function getListSummaryBaseParams(array $params, array $config): array
	{
		$preserve = $config['summaryBaseFilters'] ?? [];
		$params['keyword'] = '';

		if(!in_array('tagid', $preserve, true)) {
			$params['tagid'] = 0;
		}

		foreach(array_keys($config['filters'] ?? []) as $name) {
			if(!in_array($name, $preserve, true)) {
				unset($params[$name]);
			}
		}

		return $params;
	}

	protected function hasListSummaryFilters(array $params, array $config): bool
	{
		$preserve = $config['summaryBaseFilters'] ?? [];

		if(trim((string)($params['keyword'] ?? '')) !== '') {
			return true;
		}

		if(
			!in_array('tagid', $preserve, true)
			&& ($config['tags'] ?? true) !== false
			&& (int)($params['tagid'] ?? 0) > 0
		) {
			return true;
		}

		foreach(array_keys($config['filters'] ?? []) as $name) {
			if(in_array($name, $preserve, true)) {
				continue;
			}

			$value = $params[$name] ?? null;

			if(is_array($value)) {
				if($value) return true;
				continue;
			}

			if($value !== null && $value !== '' && $value !== '0' && $value !== 'all') {
				return true;
			}
		}

		return false;
	}

	protected function normalizeListSummaryValues(array $values, array $currencies = []): array
	{
		if(
			array_key_exists('', $values)
			&& Zend_Registry::isRegistered('Zend_Currency')
		) {
			$currency = Zend_Registry::get('Zend_Currency');
			$currencyCode = trim((string)$currency->getShortName());

			if($currencyCode !== '') {
				$values[$currencyCode] = ($values[$currencyCode] ?? 0.0)
					+ (float)$values[''];
				unset($values['']);
			}
		}

		foreach($currencies as $currency) {
			if(!array_key_exists($currency, $values)) {
				$values[$currency] = 0.0;
			}
		}

		if(!$values) {
			$values[''] = 0.0;
		}

		ksort($values);

		return $values;
	}

	protected function sameListSummaryValues(array $left, array $right): bool
	{
		if(array_keys($left) !== array_keys($right)) {
			return false;
		}

		foreach($left as $currency => $value) {
			if(abs((float)$value - (float)$right[$currency]) > 0.00001) {
				return false;
			}
		}

		return true;
	}

	protected function assignPagination(array $params, $records, $items, $toolbar): void
	{
		if ($records === null) {
			return;
		}

		$limit = (int)($params['limit'] ?? 25);
		$page = (int)($params['page'] ?? 1);

		if ($limit <= 0) {
			$limit = $records > 0 ? $records : 1;
		}

		if ($page <= 0) {
			$page = 1;
		}

		$count = is_countable($items) ? count($items) : 0;
		$start = $records > 0 ? (($page - 1) * $limit) + 1 : 0;
		$end = $records > 0 ? min($start + $count - 1, $records) : 0;
		$pages = $limit > 0 ? (int)ceil($records / $limit) : 1;

		$this->view->pagination = [
			'count' => $count,
			'start' => $start,
			'end' => $end,
			'records' => $records,
			'page' => $page,
			'limit' => $limit,
			'pages' => $pages,
		];

		if ($toolbar->getElement('page')) {
			$pageOptions = [];

			for ($i = 1; $i <= $pages; $i++) {
				$pageOptions[(string)$i] = (string)$i;
			}

			$toolbar->addOptions('page', $pageOptions, 'replace');
			$toolbar->setValue('page', (string)$page);
		}
	}

	protected function getLatestOrdering(string $dbClass, string $fetchMethod, string $sortMethod, array $args): int
	{
		$db = new $dbClass();
		$rows = call_user_func_array([$db, $fetchMethod], $args);

		$latest = 0;

		foreach ($rows as $row) {
			$ordering = (int)($row['ordering'] ?? $row->ordering ?? 0);

			if ($ordering > $latest) {
				$latest = $ordering;
			}
		}

		return $latest;
	}

	protected function resetOrdering(string $dbClass, string $fetchMethod, string $sortMethod, array $args): void
	{
		$db = new $dbClass();
		$rows = call_user_func_array([$db, $fetchMethod], $args);

		$i = 1;

		foreach ($rows as $row) {
			$id = (int)($row['id'] ?? $row->id ?? 0);
			$ordering = (int)($row['ordering'] ?? $row->ordering ?? 0);

			if ($id > 0 && $ordering !== $i) {
				$db->$sortMethod($id, $i);
			}

			$i++;
		}
	}

	protected function assignMessages(): void
	{
		$this->view->messages = array_merge(
			$this->_flashMessenger->getMessages(),
			$this->_flashMessenger->getCurrentMessages()
		);

		$this->_flashMessenger->clearCurrentMessages();
	}

	protected function toErrorMessages(array $errors, DEEC_Form $form): array
	{
		$out = [];

		foreach ($errors as $field => $codes) {
			if (empty($codes) || !is_array($codes)) {
				continue;
			}

			$out[$field] = [];

			foreach ($codes as $code) {
				$out[$field][] = $this->translateFormErrorCode((string)$code, $form, (string)$field);
			}

			$out[$field] = array_values(array_unique(array_filter($out[$field])));
		}

		return $out;
	}

	protected function translateFormErrorCode(string $code, DEEC_Form $form, string $field = ''): string
	{
		switch ($code) {
			case 'required':
				return 'Dieses Feld ist erforderlich.';
			case 'email':
				return 'Bitte geben Sie eine gültige E-Mail-Adresse ein.';
			case 'number':
				return 'Bitte geben Sie eine Zahl ein.';
			case 'min':
				return 'Der eingegebene Wert ist zu klein.';
			case 'max':
				return 'Der eingegebene Wert ist zu groß.';
			case 'pattern':
				return 'Das Format ist ungültig.';
			default:
				return 'Ungültige Eingabe.';
		}
	}
}
