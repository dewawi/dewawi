<?php

abstract class DEEC_Controller_DocumentAction extends DEEC_Controller_Action
{
	protected function buildEditViewModel(int $id, array $row): array
	{
		$viewModel = parent::buildEditViewModel($id, $row);
		$viewModel['documentValidation'] = $this->getDocumentValidation($row);
		$viewModel['documentContext'] = $this->getDocumentContext($row);
		return $viewModel;
	}

	// The documents, open tasks, open emails (also of the other documents of the case) and contact that belong together with the document (partials/document-context.phtml).
	protected function getDocumentContext(array $row): array
	{
		$type = $this->getRequest()->getControllerName();
		return (new Application_Service_DocumentContext())->build(DEEC_Document_Chain::seeds($type, $row), ['current' => ['type' => $type, 'id' => (int)$row['id']],
			'contact' => (int)($row['contactid'] ?? 0), 'matters' => ['type' => $type, 'id' => (int)$row['id']], 'casematters' => true]);
	}

	protected function beforeView(array $row): void
	{
		$this->ensurePdfDocumentExists((int)$row['id']);
	}

	protected function buildViewForm(array $row)
	{
		$factoryClass = $this->getReadonlyFormFactoryClass();

		if(!$factoryClass || !class_exists($factoryClass)) {
			$form = parent::buildViewForm($row);
		} else {
			$factory = new $factoryClass();
			$form = $factory->build($this->getFormClass(), $row, Zend_Registry::get('Zend_Locale'));
		}

		$request = $this->getRequest();
		$module = $request->getModuleName();
		$controller = $request->getControllerName();
		if ((new DEEC_Permission((array)$this->_user))->hasPermission($module, $controller, 'edit')) {
			$form->setReadonlyEditableFields(['notes']);
			$form->setElementData('notes', ['attribs' => [
				'data-document-note' => 1,
				'data-module' => $module,
				'data-controller' => $controller,
				'data-id' => (int)$row['id'],
			]]);
		}

		return $form;
	}

	public function editAction()
	{
		$request = $this->getRequest();
		if (!$request->isPost()) return parent::editAction();

		$id = (int)$this->_getParam('id', 0);
		$row = $this->loadRow($id);
		if (!$row || !$this->isReadonlyState($row)) return parent::editAction();

		$this->disableView();
		$post = (array)$request->getPost();
		$permission = new DEEC_Permission((array)$this->_user);
		if (!$permission->hasPermission($request->getModuleName(), $request->getControllerName(), 'edit')
			|| array_keys($post) !== ['notes'] || !is_string($post['notes'])) {
			$this->getResponse()->setHttpResponseCode(403);
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_DOCUMENT_READONLY']);
		}

		if ($this->_helper->Access->isLocked($row['locked'] ?? 0, $row['lockedtime'] ?? null, $this->_user['id'])) {
			return $this->_helper->json(['ok' => false, 'message' => 'locked']);
		}

		$formClass = $this->getFormClass();
		$form = new $formClass();
		if (!$form->isValidPartial($post)) {
			return $this->_helper->json(['ok' => false, 'errors' => $this->toErrorMessages($form->getErrors(), $form)]);
		}

		$values = $form->getFilteredValuesPartial($post);
		if ((string)($row['notes'] ?? '') !== $values['notes']) {
			try {
				$this->getDb()->updateById($id, $values);
			} catch (Exception $e) {
				error_log((string)$e);
				return $this->_helper->json(['ok' => false, 'message' => 'save_failed']);
			}
		}

		return $this->sendSaveResponse($id, $values, DEEC_Display::fromRow($form, $values, ['notes']));
	}

	protected function getViewAssigns(array $row, $form): array
	{
		$controller = $this->getRequest()->getControllerName();
		$contact = $this->getViewContact($row);

		$assign = [
			'contact' => $contact,
			'documentContext' => $this->getDocumentContext($row),
		];
		// A draft has no number to send yet: its read view shows only the message history, and no PDF attachment is prepared.
		if (!$this->isReadonlyState($row)) return $assign;
		// Without the send permission (add) neither sending nor uploading attachments is possible: only the history is shown.
		$permission = new DEEC_Permission((array)Zend_Registry::get('User'));
		if (!$permission->getObjectContext($row['id'] ?? 0, $this->getRequest()->getModuleName(), $controller, 'send')) return $assign;

		$emailFactory = $this->getEmailFormFactory();
		if($emailFactory) {
			$assign['emailForm'] = $emailFactory->build($row, $contact, $controller);
		}

		$attachmentService = $this->getAttachmentService();
		if($attachmentService) {
			$assign = array_merge(
				$assign,
				$attachmentService->sync($row, $contact, $controller)
			);
		}

		return $assign;
	}

	protected function getViewContact(array $row): array
	{
		if(empty($row['contactid'])) {
			return [];
		}

		$client = Zend_Registry::get('Client');
		$contactClientId = !empty($client['parentid']) ? (int)($client['modules']['contacts'] ?? 0) : (int)$client['id'];
		if ($contactClientId <= 0) return [];

		$contactDb = (new Contacts_Model_DbTable_Contact())->setClientId($contactClientId);

		return $contactDb->getContactWithID((int)$row['contactid']) ?: [];
	}

	protected function beforeCreate(array $data): array
	{
		$data = parent::beforeCreate($data);
		$data += ['subtotal' => 0, 'taxes' => 0, 'total' => 0];

		$data['responsibleid'] = (int)$this->_user['id'];
		$data['responsible'] = (string)$this->_user['name'];

		return $data;
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		$current = $this->getDb()->getByIdForUpdate((int)$row['id']);
		if (!$current || $this->isReadonlyState($current)) {
			throw new RuntimeException('Document is not editable');
		}
		$row = $current;
		if (($values['state'] ?? null) == 105 && $this->getRequest()->getModuleName() === 'sales'
			&& (new Sales_Service_DocumentRevisionService())->relation((int)$row['id'], $this->getRequest()->getControllerName(), (int)$row['clientid'])) {
			throw new RuntimeException('DOCUMENT_CHANGES_ADMIN_REQUIRED');
		}

		if(array_key_exists('responsibleid', $values)) {
			$responsibleId = (int)$values['responsibleid'];

			if($responsibleId) {
				$users = new Users_Model_DbTable_User();
				$user = $users->getUser($responsibleId);
				if ($responsibleId !== (int)$this->_user['id'] && ((int)$user['clientid'] !== (int)$row['clientid'] || empty($user['activated']) || !empty($user['deleted']))) throw new InvalidArgumentException('Invalid responsible user');

				$values['responsible'] = $user['name'];
			} else {
				$values['responsibleid'] = null;
				$values['responsible'] = null;
			}
		}

		if(array_key_exists('state', $values)) {
			$oldState = (int)($row['state'] ?? 0);
			$newState = (int)$values['state'];

			if($newState !== $oldState) {
				if($newState === 105) {
					$values['completed'] = 1;

					if(empty($row['completeddate'])) {
						$values['completeddate'] = $this->_date;
						$values['completedby'] = (int)$this->_user['id'];
					}
				}

				if($newState === 106) {
					$values['cancelled'] = 1;
					$values['cancelleddate'] = $this->_date;
					$values['cancelledby'] = (int)$this->_user['id'];
				}
			}
		}

		return parent::beforeEditSave($values, $row);
	}

	protected function validateDocumentContactperson(array $values, array $row): array
	{
		if (!array_key_exists('contactpersonid', $values) && !array_key_exists('contactid', $values)) return $values;

		$contactChanged = array_key_exists('contactid', $values)
			&& (string)$values['contactid'] !== (string)($row['contactid'] ?? '');
		$personExplicit = array_key_exists('contactpersonid', $values);
		$contactpersonId = (int)($personExplicit ? $values['contactpersonid'] : ($row['contactpersonid'] ?? 0));

		if ($contactpersonId <= 0) {
			if ($personExplicit) $values['contactpersonid'] = null;
			return $values;
		}

		$client = Zend_Registry::get('Client');
		$contactClientId = !empty($client['parentid']) ? (int)($client['modules']['contacts'] ?? 0) : (int)$client['id'];
		if ($contactClientId <= 0) throw new InvalidArgumentException('Contact client context is missing.');

		$contactDb = (new Contacts_Model_DbTable_Contact())->setClientId($contactClientId);
		$contact = $contactDb->getContactWithID((int)($values['contactid'] ?? $row['contactid'] ?? 0));

		$contactpersonDb = (new Contacts_Model_DbTable_Contactperson())->setClientId($contactClientId);
		if ($contact && $contactpersonDb->belongsToContact($contactpersonId, (int)$contact['id'])) {
			if ($personExplicit) $values['contactpersonid'] = $contactpersonId;
			return $values;
		}

		if ($contactChanged && !$personExplicit) {
			$values['contactpersonid'] = null;
			return $values;
		}

		throw new InvalidArgumentException('Contact person does not belong to the selected contact.');
	}

	protected function getReadonlyFormFactoryClass(): ?string
	{
		$module = ucfirst($this->getRequest()->getModuleName());

		return $module . '_Service_ReadonlyFormFactory';
	}

	protected function getEmailFormFactory()
	{
		$className = ucfirst($this->getRequest()->getModuleName()) . '_Service_EmailFormFactory';

		if(!class_exists($className)) {
			return null;
		}

		return new $className();
	}

	protected function getAttachmentService()
	{
		$className = ucfirst($this->getRequest()->getModuleName()) . '_Service_AttachmentService';

		if(!class_exists($className)) {
			return null;
		}

		return new $className();
	}

	public function previewAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$templateId = (int)$this->_getParam('templateid', 0);
		$isAjax = $this->getRequest()->isXmlHttpRequest();
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);

		$row = $this->loadRow($id);
		if (!$row) {
			return $this->handleDocumentNotFound($isAjax);
		}

		try {
			$result = $this->generatePdfDocument($id, [
				'output' => $isAjax ? 'file' : 'inline', 'templateid' => $templateId ?: null,
				'storage' => 'cache', 'overwrite' => true,
			]);
		} catch (RuntimeException | InvalidArgumentException $error) {
			if (!DEEC_Permission::isDocumentReadonly($this->getRequest()->getModuleName(), $this->getRequest()->getControllerName(), $row)) throw $error;
			$this->disableView();
			try { $result = (new DEEC_DocumentReview())->openViewingCopy($id, $this->getRequest()->getModuleName(), $this->getRequest()->getControllerName()); }
			catch (RuntimeException | InvalidArgumentException | JsonException $failure) {
				error_log('Document preview unavailable: ' . $failure->getMessage()); $this->getResponse()->setHttpResponseCode(404);
				if ($isAjax) return $this->_helper->json(['ok' => false]);
				return;
			}
		}

		if ($isAjax) {
			$this->disableView();

			if (isset($result['stream']) && is_resource($result['stream'])) fclose($result['stream']);
			$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
			$url = DEEC_Permission::isDocumentReadonly($this->getRequest()->getModuleName(), $this->getRequest()->getControllerName(), $row)
				? $this->view->url(['module' => $this->getRequest()->getModuleName(), 'controller' => $this->getRequest()->getControllerName(), 'action' => 'preview', 'id' => $id], null, true) : ($result['url'] ?? null);
			return $this->_helper->json([
				'ok' => true,
				'url' => $url,
				'filename' => $result['filename'] ?? null,
				'validation' => $this->localizeDocumentValidation($this->getDocumentValidation($row)),
			]);
		}

		if (isset($result['stream'])) return $this->sendReviewPdfResponse($result, 'inline');
		return $this->sendPdfResponse($result);
	}

	public function reviseAction()
	{
		$this->disableView(); $request = $this->getRequest(); $response = $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		if (!$request->isPost()) { $response->setHttpResponseCode(405)->setHeader('Allow', 'POST', true); return; }
		try {
			$type = $request->getControllerName(); $id = (int)$this->_getParam('id'); $post = (array)$request->getPost();
			if ($request->getModuleName() !== 'sales' || !is_string($post['csrf_token'] ?? null) || !hash_equals(Sales_Service_DocumentRevisionService::token($type, $id), $post['csrf_token'])) throw new RuntimeException('DOCUMENT_CHANGES_ACCESS_DENIED');
			if (!is_string($post['reason'] ?? null) || !is_string($post['request_key'] ?? null)) throw new RuntimeException('DOCUMENT_CHANGES_REASON_REQUIRED');
			$newId = (new Sales_Service_DocumentRevisionService())->create($id, $type, $post['reason'], $post['request_key']);
			return $this->_helper->redirector->gotoSimple('edit', $type, 'sales', ['id' => $newId]);
		} catch (RuntimeException | InvalidArgumentException $error) { $response->setHttpResponseCode(409)->setBody($this->view->escape($this->view->translate($error->getMessage()))); }
	}

	public function downloadAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$row = $this->loadRow($id);
		if (!$row) return $this->handleDocumentNotFound(false);
		try {
			$result = $this->generatePdfDocument($id, ['output' => 'download', 'storage' => 'cache', 'overwrite' => true]);
		} catch (RuntimeException | InvalidArgumentException $error) {
			$request = $this->getRequest();
			if (!DEEC_Permission::isDocumentReadonly($request->getModuleName(), $request->getControllerName(), $row)) throw $error;
			$this->disableView();
			if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) { $this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'GET, HEAD', true); return; }
			try { $copy = (new DEEC_DocumentReview())->openViewingCopy($id, $request->getModuleName(), $request->getControllerName()); }
			catch (RuntimeException | InvalidArgumentException | JsonException $failure) { error_log('Document download unavailable: ' . $failure->getMessage()); $this->getResponse()->setHttpResponseCode(404); return; }
			return $this->sendReviewPdfResponse($copy, 'attachment');
		}
		return $this->sendPdfResponse($result);
	}

	public function originalreviewAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		$response = $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		if (!$request->isPost()) { $response->setHttpResponseCode(405)->setHeader('Allow', 'POST', true); return; }
		try {
			$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (!$id) throw new RuntimeException('Invalid document identity');
			$service = new DEEC_DocumentRecovery();
			$job = $service->job($id, $request->getModuleName(), $request->getControllerName());
			$post = (array)$request->getPost();
			if (($post['operation'] ?? '') === 'upload') {
				$upload = new Zend_File_Transfer_Adapter_Http();
				$upload->addValidator('Count', false, 1);
				$upload->addValidator('Size', false, ['min' => 1, 'max' => 10240000]);
				$upload->addValidator('Extension', false, 'pdf');
				$files = $upload->getFileInfo();
				if (count($files) !== 1 || !isset($files['original_pdf']) || !$upload->isUploaded('original_pdf') || !$upload->isValid('original_pdf')) throw new RuntimeException('Invalid PDF upload');
				$file = $files['original_pdf'];
				$service->upload($job, $post, $file['tmp_name'], $file['name']);
			} elseif (($post['operation'] ?? '') === 'approve') $service->approve($job, $post);
			else throw new RuntimeException('Invalid original review operation');
			$this->_helper->redirector('view', $request->getControllerName(), $request->getModuleName(), ['id' => $id]);
		} catch (RuntimeException | InvalidArgumentException | JsonException $error) {
			error_log('Document original review refused: ' . $error->getMessage());
			$response->setHttpResponseCode(409)->setBody($this->view->escape($this->view->translate('DOCUMENTS_ORIGINAL_REVIEW_FAILED')));
		}
	}

	public function reconstructedAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		$response = $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) { $response->setHttpResponseCode(405)->setHeader('Allow', 'GET, HEAD', true); return; }
		try {
			$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (!$id) throw new RuntimeException('Invalid document identity');
			$result = (new DEEC_DocumentReview())->openViewingCopy($id, $request->getModuleName(), $request->getControllerName());
		} catch (RuntimeException | InvalidArgumentException | JsonException $error) {
			error_log('Reconstructed viewing copy unavailable: ' . $error->getMessage());
			$response->setHttpResponseCode(404);
			return;
		}
		return $this->sendReviewPdfResponse($result, 'inline');
	}

	public function reviewdownloadAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		if (!in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'GET, HEAD', true);
			return;
		}
		$id = filter_var($this->_getParam('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		$sha = $this->_getParam('sha256', '');
		$mode = $this->_getParam('mode', 'download');
		try {
			if (!$id || !is_string($sha) || !is_string($mode) || !in_array($mode, ['download', 'inline'], true)) throw new RuntimeException('Invalid review download');
			$result = (new DEEC_DocumentReview())->open($id, $request->getModuleName(), $request->getControllerName(), $sha);
		} catch (RuntimeException | InvalidArgumentException | JsonException $error) {
			$this->getResponse()->setHttpResponseCode(404)->setHeader('Cache-Control', 'private, no-store', true);
			return;
		}
		return $this->sendReviewPdfResponse($result, $mode);
	}

	protected function sendReviewPdfResponse(array $result, string $mode)
	{
		try {
			$response = $this->getResponse();
			$response->clearHeaders();
			$response->setHeader('Content-Type', 'application/pdf', true);
			$response->setHeader('Content-Disposition', ($mode === 'inline' ? 'inline' : 'attachment') . '; filename="' . rawurlencode($result['filename']) . '"; filename*=UTF-8\'\'' . rawurlencode($result['filename']), true);
			$response->setHeader('Content-Length', (string)$result['size'], true);
			$response->setHeader('X-Content-Type-Options', 'nosniff', true);
			$response->setHeader('Cache-Control', 'private, no-store', true);
			$response->setHeader('Content-Security-Policy', "sandbox; default-src 'none'", true);
			$response->setHeader('X-DEWAWI-Document-Status', $result['status'], true);
			DEEC_Emailattachment::streamResponse($result['stream'], $response, $this->getRequest()->getMethod());
		} finally { if (is_resource($result['stream'])) fclose($result['stream']); }
		exit;
	}

	protected function generatePdfDocument(int $id, array $options = []): array
	{
		$row = $this->loadRow($id);

		if (!$row) {
			throw new RuntimeException('Document not found');
		}

		if (!empty($options['finalize']) && empty($row[$this->getDocumentNumberField()])) {
			$db = $this->getDb();
			$adapter = $db->getAdapter();
			$publishedOriginal = null;
			$commitStarted = false;
			$adapter->beginTransaction();
			try {
				$row = $db->getByIdForUpdate($id);
				if (!$row) throw new RuntimeException('Document not found');
				if (empty($row[$this->getDocumentNumberField()])) {
					$this->assertDocumentCanFinalize($row);
					$this->_helper->Calculate($id, $this->getRequest()->getModuleName(), $this->getRequest()->getControllerName());
					$row = $this->loadRow($id);
					$row = $this->finalizeDocument($row);
					$result = $this->generatePdf($row, $options, true);
					$publishedOriginal = $result;
					$this->registerPdfDocument($row);
					$commitStarted = true;
					$adapter->commit();
					return $result;
				}
				$commitStarted = true;
				$adapter->commit();
			} catch (Throwable $exception) {
				$rolledBack = false;
				try { $adapter->rollBack(); $rolledBack = true; }
				catch (Throwable $rollbackException) { error_log('Document finalization rollback failed: ' . $rollbackException->getMessage()); }
				if (!$commitStarted && $rolledBack && !empty($publishedOriginal['path'])) {
					try {
						$expected = (new DEEC_DocumentArchive(BASE_PATH))->path((int)$row['clientid'], $this->getRequest()->getModuleName(), $this->getRequest()->getControllerName(), (int)$row['id'], 'pdf');
						if (hash_equals($expected, $publishedOriginal['path'])) (new DEEC_DocumentArchive(BASE_PATH))->discardUncommitted($publishedOriginal);
					} catch (Throwable $cleanupException) {
						error_log('Failed to verify uncommitted document original cleanup: ' . $cleanupException->getMessage());
					}
				}
				throw $exception;
			}
		} elseif (!empty($options['finalize'])) {
			$row = $this->finalizeDocument($row);
		}

		return $this->generatePdf($row, $options, false);
	}

	protected function generatePdf(array $row, array $options, bool $createOriginal): array
	{
		if (!$createOriginal && DEEC_Permission::isDocumentReadonly($this->getRequest()->getModuleName(), $this->getRequest()->getControllerName(), $row)
			&& (!DEEC_Emailattachment::validFilename((string)($row['filename'] ?? '')) || empty($row['contactid']))) {
			$db = new Application_Model_DbTable_Documentarchive();
			$archive = $db->getForDocument((int)$row['id'], $this->getRequest()->getModuleName(), $this->getRequest()->getControllerName());
			if ($archive) return ['path' => $db->getPath($archive), 'filename' => $archive['filename'], 'output' => $options['output'] ?? 'file', 'storage' => 'archive', 'exists' => true];
		}
		if (!$createOriginal && DEEC_Permission::isDocumentReadonly($this->getRequest()->getModuleName(), $this->getRequest()->getControllerName(), $row)) {
			$this->assertPdfDocumentArchived($row);
		}
		$pdf = new DEEC_Pdf();

		return $pdf->generate([
			'module' => $this->getRequest()->getModuleName(),
			'controller' => $this->getRequest()->getControllerName(),
			'documentId' => (int)$row['id'],
			'output' => $options['output'] ?? 'file',
			'templateid' => $options['templateid'] ?? null,
			'storage' => $options['storage'] ?? 'cache',
			'overwrite' => !empty($options['overwrite']),
			'createOriginal' => $createOriginal,
		]);
	}

	protected function assertPdfDocumentArchived(array $row): void
	{
		$archive = (new Application_Model_DbTable_Documentarchive())->getForDocument(
			(int)$row['id'], $this->getRequest()->getModuleName(), $this->getRequest()->getControllerName(), 'pdf'
		);
		if (!$archive) throw new RuntimeException('Original PDF archive metadata is unavailable');
	}

	protected function registerPdfDocument(array $row): void
	{
		(new Application_Model_DbTable_Documentarchive())->registerOriginal(
			$row,
			$this->getRequest()->getModuleName(),
			$this->getRequest()->getControllerName(),
			'pdf'
		);
	}

	protected function ensurePdfDocumentExists(int $id): void
	{
		$row = $this->loadRow($id);

		if (!$row) {
			return;
		}

		if (empty($row['id']) || empty($row['contactid']) || empty($row['clientid'])) {
			return;
		}

		$docIdField = $this->getDocumentNumberField();

		// Do not generate contact PDF before document is finalized
		if (empty($row[$docIdField]) || empty($row['filename'])) {
			return;
		}

		try {
			$this->generatePdfDocument($id, [
				'output' => 'file',
				'storage' => 'archive',
				'overwrite' => false,
			]);
		} catch (RuntimeException $e) {
			// Keep view page working even if PDF generation fails
			error_log((string)$e);
		}
	}

	protected function sendPdfResponse(array $result)
	{
		if (empty($result['path']) || !is_file($result['path'])) {
			throw new RuntimeException('PDF file not found');
		}

		$mode = $result['output'] ?? 'inline';
		$filename = $result['filename'] ?? basename($result['path']);
		DEEC_Emailattachment::checkPath($result['path']);

		$this->disableView();

		$response = $this->getResponse();
		$response->clearHeaders();
		$response->setHeader('Content-Type', 'application/pdf', true);
		$response->setHeader(
			'Content-Disposition',
			($mode === 'download' ? 'attachment' : 'inline') . '; filename="' . rawurlencode($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename),
			true
		);
		$response->setHeader('Content-Length', (string)filesize($result['path']), true);
		$response->setHeader('X-Content-Type-Options', 'nosniff', true);
		$response->setHeader('Cache-Control', 'private, no-store', true);
		$response->setHeader('Content-Security-Policy', "sandbox; default-src 'none'", true);
		$stream = fopen($result['path'], 'rb');
		if (!$stream) throw new RuntimeException('PDF file not readable');
		DEEC_Emailattachment::streamResponse($stream, $response, $this->getRequest()->getMethod());
		exit;
	}

	protected function handleDocumentNotFound(bool $isAjax)
	{
		if ($isAjax) {
			$this->disableView();

			return $this->_helper->json([
				'ok' => false,
				'message' => 'not_found',
			]);
		}

		$this->_flashMessenger->addMessage($this->getNotFoundMessage());

		return $this->_helper->redirector->gotoSimple(
			'index',
			$this->getRequest()->getControllerName(),
			$this->getRequest()->getModuleName()
		);
	}

	protected function getDocumentNumberField(): string
	{
		return $this->getRequest()->getControllerName() . 'id';
	}

	protected function isReadonlyState(array $row): bool
	{
		return DEEC_Permission::isDocumentReadonly($this->getRequest()->getModuleName(), $this->getRequest()->getControllerName(), $row);
	}

	protected function afterDelete(int $id, array $row): void
	{
		$class = $this->getPositionsDbTableClass();
		(new $class())->setClientId((int)$row['clientid'])->deletePositionsByParentId($id, false);
	}

	protected function canDeleteRow(array $row): bool
	{
		return !$this->isReadonlyState($row) && parent::canDeleteRow($row);
	}

	public function cancelAction()
	{
		if (!$this->getRequest()->isPost()) return parent::cancelAction();

		$this->disableView();
		$adapter = $this->getDb()->getAdapter();
		$adapter->beginTransaction();
		try {
			$row = $this->getDb()->getByIdForUpdate((int)$this->_getParam('id', 0));
			if (!$row || $this->isReadonlyState($row)) {
				$adapter->rollBack();
				$this->getResponse()->setHttpResponseCode(403);
				return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_DOCUMENT_READONLY']);
			}
			$id = (int)$row['id'];
			$this->getDb()->setState($id, $this->getCancelledState());
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			throw $exception;
		}

		return $this->_helper->json([
			'ok' => true,
			'id' => $id,
			'state' => $this->getCancelledState(),
			'message' => 'MESSAGES_SUCCESFULLY_CANCELLED',
		]);
	}

	protected function finalizeDocument(array $row): array
	{
		$service = $this->getDocumentFinalizeService();

		if (!$service) {
			throw new RuntimeException('Document finalize service not available');
		}

		return $service->finalize(
			$row,
			$this->getRequest()->getControllerName()
		);
	}

	protected function getDocumentFinalizeService()
	{
		$className = $this->getDocumentFinalizeServiceClass();

		if (!$className) {
			$module = ucfirst($this->getRequest()->getModuleName());
			$className = $module . '_Service_DocumentFinalizeService';
		}

		if (!class_exists($className)) {
			return null;
		}

		$service = new $className();

		if (!method_exists($service, 'finalize')) {
			throw new RuntimeException($className . ' must provide finalize()');
		}

		return $service;
	}

	protected function getDocumentFinalizeServiceClass(): ?string
	{
		return null;
	}

	protected function getDocumentValidation(array $row): array
	{
		return (new DEEC_Document_FinalizeValidator())->validate(
			$row,
			$this->getRequest()->getModuleName(),
			$this->getRequest()->getControllerName()
		);
	}

	protected function assertDocumentCanFinalize(array $row): array
	{
		return (new DEEC_Document_FinalizeValidator())->assertValid(
			$row,
			$this->getRequest()->getModuleName(),
			$this->getRequest()->getControllerName()
		);
	}

	protected function localizeDocumentValidation(array $validation): array
	{
		$titles = [
			'success' => 'DOCUMENT_VALIDATION_SUCCESS',
			'warning' => 'DOCUMENT_VALIDATION_WARNING',
			'error' => 'DOCUMENT_VALIDATION_ERROR',
		];
		$validation['title'] = $this->view->translate($titles[$validation['status']]);
		foreach (['errors', 'warnings'] as $type) {
			foreach ($validation[$type] as &$issue) {
				$issue['text'] = $this->view->translate($issue['message'], $issue['args'] ?? []);
			}
			unset($issue);
		}
		return $validation;
	}

	public function saveAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$isAjax = $this->getRequest()->isXmlHttpRequest();
		$type = $this->getRequest()->getControllerName();
		if ($this->getRequest()->getModuleName() === 'sales' && (new Sales_Service_DocumentRevisionService())->relation($id, $type, (int)$this->_user['clientid'])) {
			try { (new Sales_Service_DocumentRevisionService())->context($id, $type, 'approve'); }
			catch (RuntimeException $error) {
				$this->disableView(); $this->getResponse()->setHttpResponseCode(403);
				return $this->_helper->json(['ok' => false, 'message' => 'DOCUMENT_CHANGES_ADMIN_REQUIRED']);
			}
			$token = $this->getRequest()->getPost('csrf_token');
			if (!$this->getRequest()->isPost() || !is_string($token) || !hash_equals(Sales_Service_DocumentRevisionService::token($type, $id), $token)) {
				$this->disableView(); $this->getResponse()->setHttpResponseCode(403);
				return $this->_helper->json(['ok' => false, 'message' => 'DOCUMENT_CHANGES_ACCESS_DENIED']);
			}
		}

		if (!$this->loadRow($id)) {
			return $this->handleDocumentNotFound($isAjax);
		}

		try {
			$this->generatePdfDocument($id, [
				'finalize' => true,
				'output' => 'file',
				'storage' => 'contact',
				'overwrite' => false,
			]);
		} catch (DEEC_Document_ValidationException $exception) {
			$validation = $this->localizeDocumentValidation($exception->getValidation());
			if ($isAjax) {
				$this->disableView();
				$this->getResponse()->setHttpResponseCode(422);
				return $this->_helper->json(['ok' => false, 'validation' => $validation]);
			}

			foreach ($validation['errors'] as $issue) $this->_flashMessenger->addMessage($issue['text']);
			return $this->_helper->redirector->gotoSimple('edit', $this->getRequest()->getControllerName(), null, ['id' => $id]);
		}

		$this->_flashMessenger->addMessage('MESSAGES_SAVED');

		if ($isAjax) {
			$this->disableView();
			return $this->_helper->json([
				'ok' => true,
				'redirect' => $this->view->url([
					'module' => $this->getRequest()->getModuleName(),
					'controller' => $this->getRequest()->getControllerName(),
					'action' => 'view',
					'id' => $id,
				], null, true),
			]);
		}

		return $this->_helper->redirector->gotoSimple(
			'view',
			$this->getRequest()->getControllerName(),
			$this->getRequest()->getModuleName(),
			['id' => $id]
		);
	}

	protected function afterEditSave(int $id, array $values, array $row): void
	{
		$current = $this->getDb()->getByIdForUpdate($id);
		if (!$current || !empty($current[$this->getDocumentNumberField()])) {
			throw new RuntimeException('Document is not editable');
		}

		if (isset($values['currency'])) {
			$this->updatePositionCurrency($id, $values['currency']);
		}

		$calculation = $this->_helper->Calculate($id, $this->getRequest()->getModuleName(), $this->getRequest()->getControllerName());
		$this->setSaveCalculation($calculation['locale']);
		$this->reloadPositionsAfterSave();
	}

	protected function affectsDocumentCalculation(array $values): bool
	{
		return isset($values['taxfree']) || isset($values['currency']);
	}

	protected function updatePositionCurrency(int $documentId, string $currency): void
	{
		$className = $this->getPositionsDbTableClass();
		$positionsDb = new $className();

		foreach ($positionsDb->getPositions($documentId) as $position) {
			$positionsDb->updatePosition((int)$position->id, [
				'currency' => $currency,
			]);
		}
	}

	public function generateAction()
	{
		$id = (int)$this->_getParam('id', 0);
		$target = (string)$this->_getParam('target', '');

		$sourceModule = $this->getRequest()->getModuleName();
		$sourceController = $this->getRequest()->getControllerName();

		$row = $this->requireRow($id);
		$config = $this->getDocumentGenerateConfig($sourceController, $target);

		if (!$config) {
			throw new RuntimeException('Invalid generate target');
		}

		if (!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission($config['module'], $target, 'add')) throw new RuntimeException('Target document access denied');

		$targetDbClass = ucfirst($config['module']) . '_Model_DbTable_' . ucfirst($target);
		$targetDb = new $targetDbClass();

		$adapter = $targetDb->getAdapter();
		$adapter->beginTransaction();
		try {
			$row = $this->getDb()->getByIdForUpdate($id);
			if (!$row) throw new RuntimeException('Source document was not found');
			$data = $this->prepareGeneratedDocumentData($row, $sourceController, $target, $config);

			$positionsDbClass = $this->getPositionsDbTableClass();
			$positionsDb = new $positionsDbClass();
			$positions = $positionsDb->getPositions($id);
			// A credit note may name items blocked for sale, as it takes back what was sold. An order, invoice or purchase
			// document made from it leaves out the items blocked in its direction, with their options, and names them in
			// its internal notes.
			$left = null;
			if ($sourceController === 'creditnote') {
				[$positions, $left] = $this->withoutTradeBlocked($positions, $config['module'] === 'purchases' ? 'purchase' : 'sales');
				if ($left) $data['notes'] = trim((string)($data['notes'] ?? '') . "\n" . $left);
			}
			$data = array_intersect_key($data, array_flip($targetDb->getInfo()));
			$newId = $targetDb->create($data);

			$this->_helper->Position->copyPositions(
				$positions,
				$newId,
				[$sourceModule, $config['module']],
				[$sourceController, $target],
				$this->_date,
				null,
				$id
			);
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			throw $exception;
		}

		$this->_flashMessenger->addMessage('MESSAGES_DOCUMENT_SUCCESFULLY_GENERATED');
		if ($left) $this->_flashMessenger->addMessage($left);

		return $this->_helper->redirector->gotoSimple(
			'edit',
			$target,
			$config['module'],
			['id' => $newId]
		);
	}

	// The positions without those of items blocked in the direction and without the options of such a position, and the
	// sentence naming the positions left out (null when none is).
	protected function withoutTradeBlocked(iterable $positions, string $direction): array
	{
		$itemDb = new Items_Model_DbTable_Item();
		$items = [];
		$left = [];
		foreach ($positions as $position) {
			$itemId = (int)$position->itemid;
			if ($itemId > 0 && !array_key_exists($itemId, $items)) $items[$itemId] = $itemDb->getItemForEdit($itemId);
			if ($itemId > 0 && $items[$itemId] && Items_Model_Entity_Item::tradeBlocked($items[$itemId], $direction)) $left[(int)$position->id] = $position;
		}
		$kept = [];
		$masters = [];
		foreach ($positions as $position) {
			if (!isset($left[(int)$position->id]) && !isset($left[(int)$position->masterid])) $kept[] = $position;
			elseif (isset($left[(int)$position->masterid]) && !isset($left[(int)$position->id])) $masters[(int)$position->masterid] = true;
		}
		if (!$left) return [$kept, null];
		$names = [];
		foreach ($left as $id => $position) {
			$name = trim((string)$position->title) . ((string)$position->sku !== '' ? ' (' . $position->sku . ')' : '');
			$names[] = isset($masters[$id]) ? $this->view->translate('MESSAGES_DOCUMENT_GENERATED_WITH_OPTIONS', [$name]) : $name;
		}
		$key = $direction === 'purchase' ? 'MESSAGES_DOCUMENT_GENERATED_PURCHASE_BLOCKED' : 'MESSAGES_DOCUMENT_GENERATED_SALES_BLOCKED';
		return [$kept, $this->view->translate($key, [implode(', ', $names)])];
	}

	protected function getDocumentGenerateConfig(string $source, string $target): ?array
	{
		$fullSalesReset = [
			'invoiceid', 'invoicedate',
			'deliveryorderid', 'deliveryorderdate',
			'quoteid', 'quotedate',
			'salesorderid', 'salesorderdate',
			'deliverydate',
			'prepayment',
			'ebayorderid',
		];

		$purchaseToSalesReset = [
			'purchaseorderid', 'purchaseorderdate',
			'quoterequestid', 'quoterequestdate',
			'quoteid', 'quotedate',
			'salesorderid', 'salesorderdate',
			'invoiceid', 'invoicedate',
		];

		$map = [
			'quote' => [
				'salesorder' => ['module' => 'sales'],
				'invoice' => ['module' => 'sales'],
				'deliveryorder' => ['module' => 'sales'],
				'quoterequest' => ['module' => 'purchases', 'clearBilling' => true],
				'purchaseorder' => ['module' => 'purchases', 'clearBilling' => true],
				'process' => ['module' => 'processes', 'processDefaults' => true],
			],

			'salesorder' => [
				'quote' => ['module' => 'sales', 'unset' => ['salesorderid', 'salesorderdate', 'quoteid', 'quotedate']],
				'invoice' => ['module' => 'sales'],
				'deliveryorder' => ['module' => 'sales'],
				'quoterequest' => ['module' => 'purchases', 'clearBilling' => true],
				'purchaseorder' => ['module' => 'purchases', 'clearBilling' => true],
				'process' => [
					'module' => 'processes',
					'processDefaults' => true,
					'unset' => ['quotedate', 'orderdate', 'templateid', 'language', 'filename'],
				],
			],

			'invoice' => [
				'quote' => ['module' => 'sales', 'unset' => $fullSalesReset],
				'salesorder' => ['module' => 'sales', 'unset' => $fullSalesReset],
				'deliveryorder' => ['module' => 'sales', 'unset' => ['deliveryorderid', 'deliveryorderdate', 'prepayment', 'ebayorderid']],
				'creditnote' => ['module' => 'sales', 'unset' => ['deliveryorderid', 'deliveryorderdate', 'prepayment', 'ebayorderid']],
				'quoterequest' => [
					'module' => 'purchases',
					'clearBilling' => true,
					'unset' => ['deliveryorderid', 'deliveryorderdate', 'prepayment', 'ebayorderid'],
				],
				'purchaseorder' => [
					'module' => 'purchases',
					'clearBilling' => true,
					'unset' => ['deliveryorderid', 'deliveryorderdate', 'prepayment', 'ebayorderid'],
				],
				'process' => [
					'module' => 'processes',
					'processDefaults' => true,
					'copy' => ['prepaymenttotal' => 'prepayment'],
					'unset' => ['quotedate', 'orderdate', 'prepayment', 'ebayorderid', 'templateid', 'language', 'filename'],
				],
			],

			'deliveryorder' => [
				'salesorder' => [
					'module' => 'sales',
					'unset' => [
						'deliveryorderid', 'deliveryorderdate',
						'quoteid', 'quotedate',
						'salesorderid', 'salesorderdate',
						'invoiceid', 'invoicedate',
					],
				],
				'invoice' => ['module' => 'sales'],
				'quoterequest' => ['module' => 'purchases', 'clearBilling' => true, 'unset' => ['deliveryorderid', 'deliveryorderdate']],
				'purchaseorder' => ['module' => 'purchases', 'clearBilling' => true, 'unset' => ['deliveryorderid', 'deliveryorderdate']],
			],

			'creditnote' => [
				'salesorder' => [
					'module' => 'sales',
					'unset' => [
						'creditnoteid', 'creditnotedate',
						'quoteid', 'quotedate',
						'salesorderid', 'salesorderdate',
						'invoiceid', 'invoicedate',
					],
				],
				'invoice' => ['module' => 'sales', 'unset' => ['invoiceid', 'invoicedate']],
				'quoterequest' => [
					'module' => 'purchases',
					'clearBilling' => true,
					'unset' => [
						'creditnoteid', 'creditnotedate',
						'quoteid', 'quotedate',
						'salesorderid', 'salesorderdate',
						'invoiceid', 'invoicedate',
					],
				],
				'purchaseorder' => [
					'module' => 'purchases',
					'clearBilling' => true,
					'unset' => [
						'creditnoteid', 'creditnotedate',
						'quoteid', 'quotedate',
						'salesorderid', 'salesorderdate',
						'invoiceid', 'invoicedate',
					],
				],
			],

			'reminder' => [
				'salesorder' => ['module' => 'sales', 'unset' => ['reminderid', 'reminderdate']],
				'invoice' => ['module' => 'sales', 'unset' => ['reminderid', 'reminderdate']],
				'quoterequest' => ['module' => 'purchases', 'clearBilling' => true, 'unset' => ['reminderid', 'reminderdate']],
				'purchaseorder' => ['module' => 'purchases', 'clearBilling' => true, 'unset' => ['reminderid', 'reminderdate']],
				'process' => ['module' => 'processes', 'processDefaults' => true],
			],

			'quoterequest' => [
				'salesorder' => ['module' => 'sales', 'unset' => ['quoterequestid', 'quoterequestdate', 'quoteid', 'quotedate', 'salesorderid', 'salesorderdate', 'invoiceid', 'invoicedate']],
				'invoice' => ['module' => 'sales', 'unset' => ['quoterequestid', 'quoterequestdate', 'quoteid', 'quotedate', 'salesorderid', 'salesorderdate', 'invoiceid', 'invoicedate']],
				'purchaseorder' => ['module' => 'purchases', 'clearBilling' => true],
			],

			'purchaseorder' => [
				'salesorder' => ['module' => 'sales', 'unset' => $purchaseToSalesReset],
				'invoice' => ['module' => 'sales', 'unset' => $purchaseToSalesReset],
				'quoterequest' => [
					'module' => 'purchases',
					'clearBilling' => true,
					'unset' => [
						'purchaseorderid', 'purchaseorderdate',
						'quoteid', 'quotedate',
						'salesorderid', 'salesorderdate',
						'invoiceid', 'invoicedate',
					],
				],
			],
		];

		return $map[$source][$target] ?? null;
	}

	protected function prepareGeneratedDocumentData(array $data, string $source, string $target, array $config): array
	{
		$data['state'] = 100;
		$data['completed'] = 0;
		$data['completeddate'] = null;
		$data['completedby'] = 0;
		$data['cancelled'] = 0;
		$data['cancelleddate'] = null;
		$data['cancelledby'] = 0;
		$data['pinned'] = 0;
		$data['modified'] = null;
		$data['modifiedby'] = 0;
		$data['locked'] = 0;
		$data['lockedtime'] = null;

		foreach (($config['copy'] ?? []) as $targetField => $sourceField) {
			$data[$targetField] = $data[$sourceField] ?? null;
		}

		unset($data['id'], $data['filename'], $data[$target . 'id'], $data[$target . 'date']);

		foreach (($config['unset'] ?? []) as $field) {
			unset($data[$field]);
		}

		if (!empty($config['clearBilling'])) {
			$data = $this->clearBillingDataForPurchaseDocument($data);
		}

		if (!empty($config['processDefaults'])) {
			$data['deliverystatus'] = 'deliveryIsWaiting';
			$data['supplierorderstatus'] = 'supplierNotOrdered';
			$data['paymentstatus'] = 'waitingForPayment';

			unset(
				$data['pdfshowprices'],
				$data['pdfshowdiscounts'],
				$data['pdfshowoptions'],
				$data['pdfshowattributes'],
				$data['pdfshowcover'],
				$data['pdfshowimages'],
				$data['pdfshowpositionimages']
			);
		}

		return $data;
	}

	protected function clearBillingDataForPurchaseDocument(array $data): array
	{
		$data['billingname1'] = '';
		$data['billingname2'] = '';
		$data['billingdepartment'] = '';
		$data['billingstreet'] = '';
		$data['billingpostcode'] = '';
		$data['billingcity'] = '';
		$data['billingcountry'] = '';

		if (empty($data['shippingname1'])) {
			$data['shippingname1'] = $data['billingname1'];
			$data['shippingname2'] = $data['billingname2'];
			$data['shippingdepartment'] = $data['billingdepartment'];
			$data['shippingstreet'] = $data['billingstreet'];
			$data['shippingpostcode'] = $data['billingpostcode'];
			$data['shippingcity'] = $data['billingcity'];
			$data['shippingcountry'] = $data['billingcountry'];
			$data['shippingphone'] = '';
		}

		return $data;
	}

	protected function beforeCopy(int $id): void
	{
		if (!$this->getDb()->getByIdForUpdate($id)) throw new RuntimeException('Source document was not found');
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		$this->copyPositions($oldId, $newId);
	}

	protected function copyPositions(int $oldId, int $newId): void
	{
		$positionsDbClass = $this->getPositionsDbTableClass();

		if(!class_exists($positionsDbClass)) {
			return;
		}

		$positionsDb = new $positionsDbClass();

		if(!method_exists($positionsDb, 'getPositions')) {
			return;
		}

		$positions = $positionsDb->getPositions($oldId);

		$this->_helper->Position->copyPositions(
			$positions,
			$newId,
			$this->getRequest()->getModuleName(),
			$this->getRequest()->getControllerName(),
			$this->_date,
			null,
			$oldId
		);
	}

	protected function getPositionsDbTableClass(): string
	{
		return $this->getModuleClassPrefix()
			. '_Model_DbTable_'
			. $this->getControllerClassName()
			. 'pos';
	}
}
