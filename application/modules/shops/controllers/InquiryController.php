<?php

class Shops_InquiryController extends Shops_Controller_Action
{
	// Shared session: CSRF tokens per form context, open drafts and the last completed result (success page, quote download).
	protected $session;
	// Working state of one opened form (one browser tab), bound to its inquiry token.
	protected $formDataSession;
	public const DRAFT_LIMIT = 8;
	protected $formConfig = [];
	protected $formRow = null;
	protected int $formId = 0;
	protected string $inquiryToken = '';
	protected string $csrfToken = '';
	// Form bounds only; each calculation and submission verifies its inputs against the locked publication again.
	protected ?array $bergcoldRanges = null;
	// Follow-up question fields per evaluated value set (see questionFields()).
	protected array $questionCache = [];

	public function init()
	{
		parent::init();

		$this->session = new Zend_Session_Namespace('MultiStepForm');
		$this->formDataSession = new stdClass();
		if ($this->getRequest()->getActionName() !== 'index') return;

		$this->formId = (int)$this->_getParam('id', 0);
		$inquiryformDb = new Shops_Model_DbTable_Inquiryform();
		$this->formRow = $this->formId > 0 ? $inquiryformDb->getInquiryform($this->formId) : null;
		$this->formConfig = $this->formRow
			? (new Shops_Model_FormConfig($inquiryformDb))->getConfig($this->formId)
			: [];

		// Tokens are bound to tenant, website and form; parallel forms and tabs no longer reset each other.
		$context = $this->_siteContext->getClientId() . ':' . $this->_siteContext->getSiteId() . ':' . $this->formId;
		$tokens = (array)($this->session->csrfTokens ?? []);
		$this->csrfToken = (string)($tokens[$context] ?? bin2hex(random_bytes(32)));
		unset($tokens[$context]);
		$this->session->csrfTokens = array_slice($tokens, 1 - self::DRAFT_LIMIT, null, true) + [$context => $this->csrfToken];

		// Every page load opens a new draft; steps continue the draft named by their inquiry token. Unknown tokens get no state.
		$drafts = (array)($this->session->drafts ?? []);
		$posted = strtolower(trim((string)$this->getRequest()->getPost('inquiry_token', '')));
		if ($this->getRequest()->isPost()) {
			if (($drafts[$posted] ?? null) === $context) $this->inquiryToken = $posted;
		} elseif ($this->formRow && $this->formConfig) {
			$this->inquiryToken = bin2hex(random_bytes(16));
			$drafts[$this->inquiryToken] = $context;
			while (count($drafts) > self::DRAFT_LIMIT) {
				Zend_Session::namespaceUnset('MultiStepForm_' . array_key_first($drafts));
				unset($drafts[array_key_first($drafts)]);
			}
			$this->session->drafts = $drafts;
		}
		if ($this->inquiryToken !== '') $this->formDataSession = new Zend_Session_Namespace('MultiStepForm_' . $this->inquiryToken);
	}

	public function indexAction()
	{
		$shop = $this->_site;
		$request = $this->getRequest();

		if (!$this->formRow || !$this->formConfig) {
			if ($request->isPost()) {
				$this->getResponse()->setHttpResponseCode(404);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_FORM_EXPIRED')]);
			}

			$this->renderSiteError(404);
			return;
		}

		$stepOrder = $this->getStepOrder();
		$step = (string)$request->getPost('step', (string)$stepOrder[0]);

		if (!isset($this->formConfig[$step])) {
			if ($request->isPost()) {
				$this->getResponse()->setHttpResponseCode(400);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_STEP_ORDER_INVALID')]);
			}

			$this->renderSiteError(404);
			return;
		}

		if (!$request->isPost()) {
			$this->initSiteLayout();
			$this->assignMessages();
		}

		$this->view->shop = $shop;
		$this->view->formRow = $this->formRow;
		$this->view->catalogSelection = $request->isPost() ? [] : $this->catalogSelectionForStep($step);
		$this->view->variantSelection = $request->isPost() ? [] : $this->variantSelectionForStep($step);
		$this->view->bergcoldSelection = $request->isPost() ? [] : $this->bergcoldSelectionForStep($step);

		$form = $this->createStepForm($step);

		// Falls Werte für den aktuellen Step vorhanden sind, ins Formular laden
		if (!empty($this->formDataSession->formData[$step])) {
			$form->setValues($this->formDataSession->formData[$step]);
		}

		// Handle form submission via AJAX
		if ($request->isPost()) {
			$this->_helper->layout()->disableLayout();
			$post = (array)$request->getPost();
			if (!$this->isReasonableSubmission($post, 200, 65536, 3)) {
				$this->getResponse()->setHttpResponseCode(413);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_SUBMISSION_TOO_LARGE')]);
			}

			$submittedToken = strtolower(trim((string)($post['inquiry_token'] ?? '')));
			if (!$this->isValidCsrf($post) || !$this->isValidInquiryToken($submittedToken)) return $this->expiredForm($post, $step, $stepOrder);
			// A restored draft names the token of its earlier attempt: an inquiry stored under it is never sent again.
			if (isset($post['resume_token']) && $this->storedDraft((string)$post['resume_token'])) return $this->alreadySent();

			$selectionSettings = $this->inquirySettings()['selection'] ?? [];
			if(($selectionSettings['method'] ?? '') === 'variant_config' && $request->getPost('preview') && $step !== $selectionSettings['step']) {
				$this->getResponse()->setHttpResponseCode(400);
				return $this->_helper->json(['status' => 'error', 'message' => 'Ungültiger Konfigurationsschritt.']);
			}

			if (!$request->getPost('back')) {
				$existing = (new Shops_Model_DbTable_Inquirydata())->getByToken($submittedToken);

				if ($existing) {
					$data = json_decode((string)$existing['data'], true);
					$result = $this->restoreInquiryResult($existing);
					$this->completeInquiry(is_array($data) ? $data : [], $result['url'], null, true, $result['status'], $this->confirmation($existing));

					return $this->_helper->redirector->gotoRoute([], 'inquiry_success', true);
				}
			}

			if (!$this->hasCompletedPriorSteps($step, $stepOrder, (array)($this->formDataSession->formData ?? []))) {
				$this->getResponse()->setHttpResponseCode(400);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_STEP_ORDER_INVALID')]);
			}

			if ($request->getPost('refresh') !== null) return $this->refreshEquipment($step, $post);

			if ($request->getPost('back')) {
				$currentIndex = array_search($step, $stepOrder);
				$form->isValid($post);
				$values = $form->getFilteredValues();
				unset($values['csrf_token'], $values['inquiry_token'], $values['next'], $values['back']);
				if($values !== ($this->formDataSession->formData[$step] ?? null)) $this->discardFollowingSteps($stepOrder, (int)$currentIndex);
				$this->formDataSession->formData[$step] = $values;
				$prevStep = $stepOrder[max(0, $currentIndex - 1)];

				$prevForm = $this->createStepForm($prevStep);
				if (!empty($this->formDataSession->formData[$prevStep])) {
					$prevForm->setValues($this->formDataSession->formData[$prevStep]);
				}

				$formHtml = $this->view->partial('inquiry/index.phtml', [
					'form' => $prevForm,
					'catalogSelection' => $this->catalogSelectionForStep($prevStep),
					'variantSelection' => $this->variantSelectionForStep($prevStep),
					'bergcoldSelection' => $this->bergcoldSelectionForStep($prevStep),
					'step' => $prevStep,
					'ajax' => true,
					'suggestions' => $this->formDataSession->suggestions ?? [],
					'suggestedItems' => $this->buildSuggestedItems($this->formDataSession->suggestions ?? []),
					'requestValues' => $this->formDataSession->requestValues ?? [],
					'formRow' => $this->formRow
				]);

				$this->_helper->json(['status'=>'ok','formHtml'=>$formHtml]);
				return;
			}

			// Populate -> validate
			if (!$form->isValid($post)) {
				// re-render the same step with errors
				$this->view->form = $form;
				$this->view->step = $step;

				$formHtml = $this->view->partial('inquiry/index.phtml', [
					'form' => $form,
					'catalogSelection' => $this->catalogSelectionForStep($step),
					'variantSelection' => $this->variantSelectionForStep($step, $form->getFilteredValues()),
					'bergcoldSelection' => $this->bergcoldSelectionForStep($step),
					'step' => $step,
					'ajax' => true,
					'errors' => $form->getErrors(),
					'suggestions' => $this->formDataSession->suggestions ?? [],
					'suggestedItems' => $this->buildSuggestedItems($this->formDataSession->suggestions ?? []),
					'requestValues' => $this->formDataSession->requestValues ?? [],
					'formRow' => $this->formRow,
				]);

				$this->_helper->json([
					'status' => 'error',
					'formHtml'=> $formHtml
				]);
				return;
			}

			// Save valid data to session under structured key
			$formValues = $form->getFilteredValues();
			unset($formValues['csrf_token'], $formValues['inquiry_token'], $formValues['next'], $formValues['back']);
			// Model and equipment in one step: equipment belongs to a chosen model only.
			if ($step === $this->combinedStep() && (string)($formValues[$selectionSettings['item_field']] ?? '') === '') $formValues[$selectionSettings['equipment']['field']] = '';
			$currentIndex = array_search($step, $stepOrder, true);
			if($formValues !== ($this->formDataSession->formData[$step] ?? null)) $this->discardFollowingSteps($stepOrder, (int)$currentIndex);
			$this->formDataSession->formData[$step] = $formValues;
			if(($selectionSettings['method'] ?? '') === 'variant_config' && $step === $selectionSettings['step']) {
				$variantSelection = $this->variantSelectionForStep($step);
				if($variantSelection['invalid']) {
					$this->getResponse()->setHttpResponseCode(400);
					return $this->_helper->json(['status' => 'error', 'message' => 'Die Konfiguration ist nicht mehr verfügbar. Bitte prüfen Sie Varianten und Optionen erneut.']);
				}
				if($variantSelection['selected'] !== null) {
					$id = (string)$variantSelection['selected']['itemid'];
					$this->formDataSession->formData[$step][$variantSelection['variant_field']] = $id;
					$form->setValue($variantSelection['variant_field'], $id);
				}
				if($request->getPost('preview')) {
					$formHtml = $this->view->partial('inquiry/index.phtml', ['form' => $form, 'step' => $step, 'ajax' => true, 'variantSelection' => $variantSelection, 'formRow' => $this->formRow]);
					return $this->_helper->json(['status' => 'ok', 'formHtml' => $formHtml]);
				}
			}

			if ($step === $this->combinedStep() && $this->evaluateSelection(array_merge([], ...array_values((array)$this->formDataSession->formData)))['invalid']) return $this->bergcoldSelectionChanged();
			$equipmentStep = $selectionSettings['equipment']['step'] ?? null;
			if (Items_Service_SelectionMethods::cooling($selectionSettings['method'] ?? '') && $equipmentStep !== null && $step === (string)$equipmentStep) {
				$offer = $this->equipmentOffer(array_merge([], ...array_values((array)$this->formDataSession->formData)));
				if (!$offer['valid']) return $this->equipmentChanged();
				// Answers to follow-up questions the changed equipment no longer brings are dropped; other answers stay.
				foreach ($offer['questions'] as $field => $asked) if (!$asked) foreach (array_keys((array)$this->formDataSession->formData) as $id) unset($this->formDataSession->formData[$id][$field]);
			}

			if (($this->inquirySettings()['selection']['method'] ?? 'form_calc') === 'form_calc' && $this->hasCalculation($this->formConfig[$step])) {
				$suggestions = $this->calculateSuggestions($this->formConfig[$step], $formValues);
				$this->formDataSession->suggestions = $suggestions;
				$this->formDataSession->suggestionStep = $step;
				$this->formDataSession->requestValues = $suggestions ? $this->normalizeRequestValues($formValues) : [];
			}
			$selectionSettings = $this->inquirySettings()['selection'] ?? [];
			if(($selectionSettings['method'] ?? '') === 'catalog' && $step === (string)($selectionSettings['step'] ?? array_key_first($this->formConfig))) {
				$this->formDataSession->catalogReady = true;
				$this->formDataSession->suggestionStep = $step;
				$this->formDataSession->suggestions = [];
				$this->formDataSession->requestValues = [];
			}

			// Get next step key
			$nextStep = $stepOrder[$currentIndex + 1] ?? null;

			if ($nextStep && isset($this->formConfig[$nextStep])) {
				$nextForm = $this->createStepForm($nextStep);
				if (!empty($this->formDataSession->formData[$nextStep])) {
					$nextForm->setValues($this->formDataSession->formData[$nextStep]);
				}

				$itemsWithImages = $this->buildSuggestedItems($this->formDataSession->suggestions ?? []);

				$this->view->suggestedItems = $itemsWithImages;

				$formHtml = $this->view->partial('inquiry/index.phtml', [
					'form' => $nextForm,
					'catalogSelection' => $this->catalogSelectionForStep($nextStep),
					'variantSelection' => $this->variantSelectionForStep($nextStep),
					'bergcoldSelection' => $this->bergcoldSelectionForStep($nextStep),
					'step' => $nextStep,
					'ajax' => true,
					'suggestions' => $this->formDataSession->suggestions ?? [],
					'suggestedItems' => $itemsWithImages ?? [],
					'requestValues' => $this->formDataSession->requestValues ?? [],
					'formRow' => $this->formRow,
				]);

				$this->_helper->json([
					'status' => 'ok',
					'formHtml' => $formHtml
				]);
	 	 		return;
			}

			// Revalidate and filter every step before persisting or selecting a product.
			if (!$this->validateCompletedSteps($stepOrder, (array)$this->formDataSession->formData)) {
				$this->getResponse()->setHttpResponseCode(400);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_FORM_INVALID')]);
			}
			$allFormValues = [];
			foreach($this->formDataSession->formData as $stepId => $stepValues) {
				$stepForm = $this->createStepForm((string)$stepId);
				$stepForm->isValid($stepValues);
				$allFormValues = array_merge($allFormValues, $stepForm->getFilteredValues());
			}
			unset($allFormValues['csrf_token'], $allFormValues['inquiry_token'], $allFormValues['next'], $allFormValues['back']);
			$selection = $this->evaluateSelection($allFormValues);
			$equipmentField = $this->inquirySettings()['selection']['equipment']['field'] ?? null;
			$equipmentValue = $equipmentField !== null ? ($allFormValues[$equipmentField] ?? '') : '';
			// The technical choice value is not inquiry data; the verified equipment is documented with the selection evidence.
			if($equipmentField !== null) unset($allFormValues[$equipmentField]);
			if(Items_Service_SelectionMethods::cooling($selection['method'])) {
				if($selection['invalid']) return $this->bergcoldSelectionChanged();
				foreach(['sku', 'item_sku', 'artikelnummer', 'titel'] as $name) if(array_key_exists($name, $allFormValues)) $allFormValues[$name] = '';
				if($selection['selected'] !== null) foreach(['sku' => 'sku', 'titel' => 'title'] as $field => $key) if(array_key_exists($field, $allFormValues)) $allFormValues[$field] = $selection['selected']['machine'][$key];
			}
			if($selection['method'] === 'variant_config') {
				if($selection['invalid']) {
					$this->getResponse()->setHttpResponseCode(400);
					return $this->_helper->json(['status' => 'error', 'message' => 'Die Konfiguration ist nicht mehr verfügbar. Bitte gehen Sie zurück und prüfen Sie Ihre Auswahl erneut.']);
				}
				if($selection['selected'] !== null) foreach(['sku' => 'sku', 'titel' => 'title'] as $field => $key) if(array_key_exists($field, $allFormValues)) $allFormValues[$field] = $selection['selected'][$key];
			}
			if($selection['method'] === 'catalog') {
				$itemField = $selection['item_field'];
				if(($allFormValues[$itemField] ?? '') !== '' && ($allFormValues[$itemField] ?? null) !== null && $selection['selected'] === null) {
					$this->getResponse()->setHttpResponseCode(400);
					return $this->_helper->json(['status' => 'error', 'message' => 'Die Artikelauswahl ist nicht mehr verfügbar. Bitte prüfen Sie Ihre Anforderungen erneut.']);
				}
				if($selection['selected'] !== null) {
					foreach(['sku' => 'sku', 'titel' => 'title'] as $field => $key) if(array_key_exists($field, $allFormValues)) $allFormValues[$field] = $selection['selected'][$key];
				}
			}

			// Datenschutz-Checkbox MUSS bestätigt sein
			$privacyOk = !empty($allFormValues['privacy']) && (int)$allFormValues['privacy'] === 1;
			if (!$privacyOk) {
				$this->_helper->json([
					'status' => 'error',
					'message' => $this->view->translate('SHOPS_ERROR_PRIVACY_REQUIRED')
				]);
				return;
			}

			// (Optional) finale Serverside-Validierung wichtiger Felder:
			if (empty($allFormValues['email']) || !filter_var($allFormValues['email'], FILTER_VALIDATE_EMAIL)) {
				$this->_helper->json([
					'status' => 'error',
					'message' => $this->view->translate('SHOPS_ERROR_EMAIL_INVALID')
				]);
				return;
			}

			try {
				$rate = $this->consumeSubmissionLimit('inquiry', 5, 3600);
			} catch (Throwable $e) {
				error_log('Shop inquiry rate limiter unavailable: ' . $e->getMessage());
				$this->getResponse()->setHttpResponseCode(503);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_SUBMISSION_UNAVAILABLE')]);
			}
			if (!$rate['allowed']) {
				$this->setRateLimitResponse((int)$rate['retryAfter']);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_RATE_LIMIT')]);
			}

			$storedData = array_merge($allFormValues, [
				'origin' => 'technical_inquiry',
				'source_path' => $this->getSourcePath(),
				'_selection' => ['method' => $selection['method'], 'eligible' => $selection['eligible'], 'reasons' => $selection['reasons']],
				'_fields' => Shops_Service_InquirySummary::definitions($this->formConfig, $allFormValues),
			]);
			if($selection['method'] === 'catalog') {
				$review = array_intersect_key($selection, array_flip(['selected', 'technical', 'commercial', 'summary', 'has_more']));
				if($review['selected'] !== null) $review['selected'] = array_intersect_key($review['selected'], array_flip(['itemid', 'sku', 'title']));
				$storedData['_selection'] += $review;
			}
			if($selection['method'] === 'variant_config') $storedData['_selection'] += array_intersect_key($selection, array_flip(['base', 'selected', 'options', 'technical', 'commercial']));
			if(Items_Service_SelectionMethods::cooling($selection['method'])) $storedData['_selection'] += ['inputs' => $selection['inputs'], 'selected' => null, 'technical' => $selection['technical'], 'commercial' => $selection['commercial']];

			$inquiryDb = new Shops_Model_DbTable_Inquirydata();
			try {
				if(Items_Service_SelectionMethods::cooling($selection['method']) && $selection['selected'] !== null) {
					// Equipment is verified again with the machine and price of the locked recommendation.
					$equipment = $equipmentField === null ? null : function(array $selected) use ($allFormValues, $equipmentField, $equipmentValue): ?array {
						$offer = $this->equipmentOffer([$equipmentField => $equipmentValue] + $allFormValues, $selected);
						if(!$offer['valid']) throw new DomainException('Selection equipment changed', Shops_Service_SelectionEquipment::CHANGED);
						return $offer['machine'] === null ? null : Shops_Service_SelectionEquipment::evidence($offer, $offer['checks']);
					};
					try { $stored = (new Shops_Service_Bergcold())->submit($this->formRow, $allFormValues, $storedData, $submittedToken, $equipment); }
					catch(DomainException|InvalidArgumentException $e) {
						if($e->getCode() === Shops_Service_SelectionEquipment::CHANGED) return $this->equipmentChanged();
						if($e->getCode() !== 429) return $this->bergcoldSelectionChanged();
						$this->getResponse()->setHttpResponseCode(429);
						return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_RATE_LIMIT')]);
					}
				} else $stored = $inquiryDb->saveOnce($this->formId, $submittedToken, $storedData);
			} catch (Throwable $e) {
				error_log('Shop inquiry could not be stored: ' . $e->getMessage());
				$this->getResponse()->setHttpResponseCode(500);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_SUBMISSION_FAILED')]);
			}

			if (!$stored['inserted']) {
				$existing = $inquiryDb->getByToken($submittedToken);
				$result = $existing ? $this->restoreInquiryResult($existing) : ['url' => null, 'status' => null];
				$this->completeInquiry($allFormValues, $result['url'], null, true, $result['status'], $existing ? $this->confirmation($existing) : null);

				return $this->_helper->redirector->gotoRoute([], 'inquiry_success', true);
			}

			$this->markSiteConversion('technical_inquiry_submitted');

			// Auto-create quote if a SKU was provided
			$quoteId = null;
			$pdfInfo = [];
			$offerStatus = $selection['eligible'] ? 'quote_failed' : 'manual_review';

			try {
				if($selection['eligible']) $quoteId = $this->createQuoteFromInquiry($allFormValues, (int)$stored['id']);
				if($selection['eligible'] && !$quoteId) {
					$offerStatus = 'manual_review';
					$this->markInquiryForReview((int)$stored['id'], 'selection_changed');
				}
			} catch (UnexpectedValueException $e) {
				$offerStatus = 'manual_review';
				$this->markInquiryForReview((int)$stored['id'], $e->getMessage() === 'sales_blocked' ? 'sales_blocked' : 'commercial_review_required');
			} catch (Throwable $e) {
				error_log('Stored shop inquiry could not create a quote: ' . $e->getMessage());
				$failedInquiry = $inquiryDb->getById((int)$stored['id']);
				if (!empty($failedInquiry['quoteid'])) $offerStatus = 'pdf_failed';
			}

			if ($quoteId) {
				$offerStatus = 'pdf_failed';
				try {
					$pdfInfo = $this->generateQuotePdf((int)$quoteId);
					$offerStatus = 'ready';
				} catch (Throwable $e) {
					error_log('Stored shop inquiry quote PDF could not be generated: ' . $e->getMessage());
				}
			}

			$storedInquiry = $this->storedInquiry((int)$stored['id']);
			$notificationSent = $this->sendInquiryNotification($allFormValues, $storedInquiry);
			if ($quoteId && !empty($pdfInfo['path'])) {
				if (!$this->sendOfferNotification($allFormValues, (string)$pdfInfo['path'], $storedInquiry)) {
					$notificationSent = false;
				}
			}

			$this->completeInquiry($allFormValues, $pdfInfo['url'] ?? null, $notificationSent, false, $offerStatus, $this->confirmation($storedInquiry['row'] ?? null));

			return $this->_helper->redirector->gotoRoute([], 'inquiry_success', true);
		}

		$this->view->form = $form;
		$this->view->step = $step;
	}

	public function successAction()
	{
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
		$this->view->formData = $this->session->submittedData ?? [];
		$this->view->downloadUrl = $this->session->downloadUrl ?? null;
		$this->view->notificationSent = $this->session->notificationSent ?? null;
		$this->view->duplicate = $this->session->duplicate ?? false;
		$this->view->offerStatus = $this->session->offerStatus ?? null;
		$this->view->confirmation = $this->session->confirmation ?? null;
		if (!$this->view->formData) {
			if ($this->getRequest()->isXmlHttpRequest()) {
				$this->getResponse()->setHttpResponseCode(400);
				return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_FORM_EXPIRED')]);
			}

			return $this->_helper->redirector->gotoRoute([], 'shop_home', true);
		}

		if ($this->getRequest()->isXmlHttpRequest()) {
			$this->assignMessages();
			$conversionEvents = $this->consumeSiteConversions();

			$formHtml = $this->view->partial('inquiry/success.phtml', [
				'formData' => $this->view->formData,
				'downloadUrl' => $this->view->downloadUrl,
				'notificationSent' => $this->view->notificationSent,
				'duplicate' => $this->view->duplicate,
				'offerStatus' => $this->view->offerStatus,
				'confirmation' => $this->view->confirmation,
			]);

			$this->_helper->json([
				'status' => 'ok',
				'formHtml' => $formHtml,
				'conversionEvents' => $conversionEvents,
			]);

			return;
		}

		$this->initSiteLayout();
		$this->assignMessages();
	}

	protected function createStepForm(string $step): Shops_Form_DynamicForm
	{
		$config = $this->formConfig;
		$selection = $this->inquirySettings()['selection'] ?? [];
		if(Items_Service_SelectionMethods::cooling($selection['method'] ?? '') && isset($selection['publication_key'])) {
			try {
				$ranges = $this->bergcoldRanges ??= Shops_Service_BergcoldPublication::with($selection, fn($publication) => $publication->formRanges());
				foreach($config as &$definitions) foreach($definitions as &$definition) {
					foreach(['water_outlet_degC' => 'water_field', 'ambient_degC' => 'ambient_field', 'required_cooling_kW' => 'capacity_field'] as $field => $mapping) if($definition['name'] === $selection[$mapping] && isset($ranges[$field])) {
						$definition['attribs']['min'] = $ranges[$field]->min; $definition['attribs']['max'] = $ranges[$field]->max;
					}
				}
				unset($definitions, $definition);
			} catch(DomainException|RuntimeException|InvalidArgumentException $e) { error_log('BERGCOLD form ranges unavailable: '.$e->getMessage()); }
		}
		if(($selection['method'] ?? '') === 'variant_config') {
			$values = array_merge([], ...array_values((array)($this->formDataSession->formData ?? [])));
			$config = (new Shops_Service_InquirySelection())->variantFormConfig($config, $selection, $values);
		}
		// Follow-up questions are part of the form only while the verified equipment brings their feature, so other answers
		// are neither shown, validated nor stored.
		$questions = array_merge([], ...array_column((array)($selection['equipment']['questions'] ?? []), 'fields'));
		if($questions && isset($config[$step]) && array_intersect($questions, array_column($config[$step], 'name'))) {
			$asked = $this->questionFields();
			$config[$step] = array_values(array_filter($config[$step], static fn($field): bool => !is_array($field) || ($asked[$field['name'] ?? ''] ?? true)));
		}
		$form = new Shops_Form_DynamicForm(
			$config,
			$step,
			$this->csrfToken,
			$this->inquiryToken
		);
		// Cooling forms name where the next step leads: the model results, or the contact details behind the equipment.
		if(Items_Service_SelectionMethods::cooling($selection['method'] ?? '') && isset($selection['publication_key'])) {
			$order = $this->getStepOrder(); $next = $order[array_search($step, $order, true) + 1] ?? null;
			if($step === (string)$selection['step']) $form->setElementData('next', ['label' => 'SHOPS_BERGCOLD_SHOW_MODELS']);
			elseif(isset($selection['equipment']) && $step === (string)$selection['equipment']['step'] && $next === end($order)) $form->setElementData('next', ['label' => 'SHOPS_FORM_NEXT_CONTACT']);
		}
		$countries = null;
		foreach($form->getElements() as $name => $element) {
			if($element['source'] !== 'country') continue;
			$countries ??= (new Shops_Model_DbTable_Country())->getCountries();
			$form->addOptions($name, ['' => $element['options'][''] ?? 'Bitte wählen'] + $countries, 'replace');
		}
		return $form;
	}

	protected function variantSelectionForStep(string $step, array $currentValues = []): array
	{
		$selection = $this->inquirySettings()['selection'] ?? [];
		if(($selection['method'] ?? '') !== 'variant_config') return [];
		$order = $this->getStepOrder();
		if(array_search($step, $order, true) < array_search($selection['step'], $order, true)) return [];
		$values = array_merge([], ...array_values((array)($this->formDataSession->formData ?? [])));
		$result = $this->evaluateSelection(array_replace($values, $currentValues));
		$result['editable'] = $step === $selection['step'];
		return $result;
	}

	protected function getStepOrder(): array
	{
		return array_map('strval', array_keys($this->formConfig));
	}

	protected function catalogSelectionForStep(string $step): array
	{
		$selection = $this->inquirySettings()['selection'] ?? [];
		if(($selection['method'] ?? '') !== 'catalog') return [];
		$order = $this->getStepOrder();
		$after = (string)($selection['step'] ?? $order[0]);
		if(array_search($step, $order, true) <= array_search($after, $order, true)) return [];
		if(empty($this->formDataSession->catalogReady)) return [];
		return $this->evaluateSelection(array_merge(...array_values((array)$this->formDataSession->formData)));
	}

	protected function bergcoldSelectionForStep(string $step, array $current = []): array
	{
		$selection = $this->inquirySettings()['selection'] ?? [];
		if(!Items_Service_SelectionMethods::cooling($selection['method'] ?? '') || !isset($selection['publication_key'])) return [];
		$order = $this->getStepOrder();
		if(array_search($step, $order, true) <= array_search($selection['step'], $order, true)) return [];
		$values = array_replace(array_merge([], ...array_values((array)($this->formDataSession->formData ?? []))), $current);
		$combined = $this->combinedStep();
		if(isset($selection['equipment'])) {
			$equipmentAt = array_search((string)$selection['equipment']['step'], $order, true);
			if($step === (string)$selection['equipment']['step'] && $combined === null) return ['equipment' => $this->equipmentOffer($values)];
			// The model can no longer be changed behind the equipment step; behind a combined step its choice is reviewed once.
			if(array_search($step, $order, true) > $equipmentAt) return $combined !== null && array_search($step, $order, true) === $equipmentAt + 1 ? ['review' => $this->equipmentOffer($values)] : [];
		}
		$result = $this->evaluateSelection($values);
		// Combined step: the equipment of the chosen model is shown below the models (see refreshEquipment()).
		if($step === $combined) $result['equipment'] = $result['selected'] === null ? null : $this->equipmentOffer($values, $result['selected']);
		// Display data only: article page, image and the customer's requirements; the choice stays bound to the calculation.
		$summary = (new Shops_Service_InquirySummary(DEEC_Translate::normalizeLocale((string)($this->_site['language'] ?? '')), [$this->view, 'translate']))->build($this->formConfig + ['_settings' => $this->inquirySettings()], $values);
		$result['requirements'] = array_values(array_filter($summary['sections'], static fn($section) => $section['key'] === 'requirements'))[0]['rows'] ?? [];
		$result['explanations'] = (new Items_Service_SelectionMethods())->explanations($selection);
		$items = new Shops_Model_DbTable_Item(); $media = new Shops_Model_DbTable_Media();
		foreach($result['candidates'] as &$candidate) {
			$item = $items->getItemBySku($candidate['machine']['sku']);
			if(!$item) continue;
			// Name and short description in the website's language; the calculation and its evidence keep the article's own.
			$text = $items->localize([$item])[0];
			$candidate['machine']['title'] = $this->view->SiteMetadata()->productTitle($text);
			if(isset($candidate['description'])) $candidate['description'] = Shops_Service_Bergcold::summary($text);
			$candidate['url'] = $this->view->SlugUrl('item', (int)$item['id']);
			$candidate['image'] = array_values(array_filter($media->getMedia((int)$item['id'], 'items', 'item'), static fn(array $row): bool => $row['type'] === 'image'))[0] ?? null;
		}
		unset($candidate);
		return $result;
	}

	// Step holding both the model choice and its equipment, or null for separate steps (or other methods).
	protected function combinedStep(): ?string
	{
		$selection = $this->inquirySettings()['selection'] ?? [];
		if(!Items_Service_SelectionMethods::cooling($selection['method'] ?? '') || !isset($selection['publication_key'], $selection['equipment']['step'])) return null;
		$step = (string)$selection['equipment']['step'];
		foreach($this->formConfig[$step] ?? [] as $field) if($field['name'] === ($selection['item_field'] ?? null)) return $step;
		return null;
	}

	// Equipment of a model chosen in the combined step, loaded below the models: the posted choice is checked against the
	// session's operating data like a step. Nothing is stored, completed, created or sent.
	protected function refreshEquipment(string $step, array $post)
	{
		$selection = $this->inquirySettings()['selection'] ?? [];
		if($this->getRequest()->getPost('refresh') !== 'equipment' || $step !== $this->combinedStep() || $this->getRequest()->getPost('back') || $this->getRequest()->getPost('next') !== null) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_STEP_ORDER_INVALID')]);
		}
		try {
			$rate = $this->consumeSubmissionLimit('inquiry_equipment', 120, 600);
		} catch (Throwable $e) {
			error_log('Shop inquiry rate limiter unavailable: ' . $e->getMessage());
			$this->getResponse()->setHttpResponseCode(503);
			return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_SUBMISSION_UNAVAILABLE')]);
		}
		if (!$rate['allowed']) {
			$this->setRateLimitResponse((int)$rate['retryAfter']);
			return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_RATE_LIMIT')]);
		}
		$form = $this->createStepForm($step);
		$form->isValid($post);
		$current = array_intersect_key($form->getFilteredValues(), array_flip([$selection['item_field'], $selection['equipment']['field']]));
		$order = $this->getStepOrder(); $values = [];
		foreach(array_slice($order, 0, (int)array_search($step, $order, true)) as $prior) $values = array_merge($values, (array)$this->formDataSession->formData[$prior]);
		$values = array_merge($values, $current);
		if((string)($values[$selection['item_field']] ?? '') === '') return $this->_helper->json(['status' => 'ok', 'equipmentHtml' => '']);
		$result = $this->evaluateSelection($values);
		if($result['invalid'] || $result['selected'] === null) {
			// The current results without the stale choice; the session keeps the visitor's last accepted state.
			$values = array_replace((array)($this->formDataSession->formData[$step] ?? []), [$selection['item_field'] => '']);
			$form = $this->createStepForm($step); $form->setValues($values);
			$formHtml = $this->view->partial('inquiry/index.phtml', ['form' => $form, 'bergcoldSelection' => $this->bergcoldSelectionForStep($step, $values), 'step' => $step, 'ajax' => true, 'notice' => 'SHOPS_BERGCOLD_SELECTION_INVALID', 'formRow' => $this->formRow]);
			$this->getResponse()->setHttpResponseCode(409);
			return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_BERGCOLD_SELECTION_INVALID'), 'formHtml' => $formHtml]);
		}
		$offer = $this->equipmentOffer($values, $result['selected']);
		return $this->_helper->json(['status' => 'ok', 'equipmentHtml' => $this->view->partial('inquiry/equipment.phtml', ['selection' => $offer, 'combined' => true])]);
	}

	// A changed recommendation never selects another machine: only the stale choice is cleared and the current results are shown
	// in its step, with every other entry kept. Customers may choose again or send the inquiry without a model.
	protected function bergcoldSelectionChanged()
	{
		$selection = $this->inquirySettings()['selection'];
		$step = null;
		foreach($this->formConfig as $id => $fields) foreach($fields as $field) if($field['name'] === $selection['item_field']) $step = (string)$id;
		// Model-derived fields (SKU, title) follow the choice and are cleared with it, in whichever step they are.
		foreach((array)$this->formDataSession->formData as $id => $stored) foreach(['sku', 'item_sku', 'artikelnummer', 'titel'] as $field) if(isset($stored[$field])) $this->formDataSession->formData[$id][$field] = '';
		$values = (array)($this->formDataSession->formData[$step] ?? []);
		$values[$selection['item_field']] = '';
		$this->formDataSession->formData[$step] = $values;
		$form = $this->createStepForm($step); $form->setValues($values);
		$formHtml = $this->view->partial('inquiry/index.phtml', ['form' => $form, 'bergcoldSelection' => $this->bergcoldSelectionForStep($step), 'step' => $step, 'ajax' => true, 'notice' => 'SHOPS_BERGCOLD_SELECTION_INVALID', 'formRow' => $this->formRow]);
		$this->getResponse()->setHttpResponseCode(409);
		return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_BERGCOLD_SELECTION_INVALID'), 'formHtml' => $formHtml]);
	}

	// Equipment of the selected model with the current prices; without a model the regular inquiry stays possible.
	protected function equipmentOffer(array $values, ?array $selected = null): array
	{
		$selection = $this->inquirySettings()['selection'];
		$mapping = Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize($this->formConfig), $selection);
		$equipment = $mapping['equipment'];
		$selected ??= $this->evaluateSelection($values)['selected'] ?? null;
		$item = $selected === null ? null : (new Shops_Model_DbTable_Item())->getItemBySku((string)$selected['machine']['sku']);
		if($item === null) return ['available' => false, 'machine' => null, 'field' => $equipment['field'], 'value' => '', 'valid' => true, 'checks' => [], 'questions' => Shops_Service_SelectionEquipment::questionFields($equipment, [])];
		$definitions = [];
		foreach(Shops_Model_FormConfig::normalize($this->formConfig) as $fields) foreach($fields as $field) $definitions[$field['name']] = $field;
		$summary = new Shops_Service_InquirySummary(DEEC_Translate::normalizeLocale((string)($this->_site['language'] ?? '')), [$this->view, 'translate']);
		$labels = (array)($this->formDataSession->equipmentLabels ?? []);
		// The design medium from the validated operating conditions (water or its water-glycol mixture); unknown without them.
		$inputs = Shops_Service_InquirySelection::coolingInputs($definitions, $mapping, $values);
		$medium = Shops_Service_SelectionEquipment::medium($inputs);
		$offer = (new Shops_Service_SelectionEquipment())->offer($item, Shops_Service_SelectionEquipment::base($selected), array_key_exists('base_price', $selected), $equipment, $definitions, $values, $values[$equipment['field']] ?? '', $labels, [$summary, 'answer'], $medium);
		// Names of shown options, so a later machine or data change can tell which choice is no longer offered.
		foreach($offer['groups'] as $group) foreach($group['options'] as $option) $labels['o:'.$option['key']] = $option['title'];
		$this->formDataSession->equipmentLabels = array_slice($labels, -400, null, true);
		// Display only: hydraulic design targets of the chosen model for its pump options (not part of the choice or its digest).
		$offer['hydraulics'] = ($selected['hydraulics']['status'] ?? null) === 'calculated' ? $selected['hydraulics'] : null;
		$offer = Shops_Service_SelectionEquipment::technical($offer, $offer['hydraulics']);
		$offer['explanations'] = (new Items_Service_SelectionMethods())->explanations($selection);
		// Follow-up points of the verified choice with the answers given so far; the values shown apply to the base unit.
		$offer['checks'] = Shops_Service_SelectionEquipment::answered(Shops_Service_SelectionEquipment::checks($offer), $equipment, $definitions, $values);
		$offer['questions'] = Shops_Service_SelectionEquipment::questionFields($equipment, $offer['checks']);
		$offer['base_unit'] = ['cooling_capacity_kW' => $selected['cooling_capacity_kW'] ?? null, 'refrigerant' => $selected['refrigerant'] ?? null];
		return $offer;
	}

	// [field => asked] of the configured follow-up questions for the visitor's current verified equipment (no model: none asked).
	protected function questionFields(): array
	{
		$values = array_merge([], ...array_values((array)($this->formDataSession->formData ?? [])));
		$key = hash('sha256', serialize($values));
		return $this->questionCache[$key] ??= $this->equipmentOffer($values)['questions'] ?? [];
	}

	// Changed equipment, prices or availability are shown for review in the equipment step; nothing is submitted silently.
	protected function equipmentChanged()
	{
		$step = (string)$this->inquirySettings()['selection']['equipment']['step'];
		$form = $this->createStepForm($step); $form->setValues((array)($this->formDataSession->formData[$step] ?? []));
		$selection = $this->bergcoldSelectionForStep($step);
		// Options that are not combinable are named in the equipment; unchanged prices and availability are not claimed as changed.
		$offer = $selection['equipment'] ?? $this->equipmentOffer(array_merge([], ...array_values((array)$this->formDataSession->formData)));
		$notice = !empty($offer['conflicts']) && empty($offer['removed']) ? 'SHOPS_EQUIPMENT_CONFLICT_CHECK' : 'SHOPS_EQUIPMENT_CHANGED';
		$formHtml = $this->view->partial('inquiry/index.phtml', ['form' => $form, 'bergcoldSelection' => $selection, 'step' => $step, 'ajax' => true, 'notice' => $notice, 'formRow' => $this->formRow]);
		$this->getResponse()->setHttpResponseCode(409);
		return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate($notice), 'formHtml' => $formHtml]);
	}

	protected function discardFollowingSteps(array $stepOrder, int $currentIndex): void
	{
		$selection = $this->inquirySettings()['selection'] ?? [];
		$cooling = Items_Service_SelectionMethods::cooling($selection['method'] ?? '');
		foreach (array_slice($stepOrder, $currentIndex + 1) as $laterStep) {
			// Changed operating conditions invalidate only the model choice; contact details stay filled in.
			if ($cooling && isset($this->formDataSession->formData[$laterStep])) {
				foreach ([$selection['item_field'] ?? '', 'sku', 'item_sku', 'artikelnummer', 'titel'] as $field) unset($this->formDataSession->formData[$laterStep][$field]);
				continue;
			}
			unset($this->formDataSession->formData[$laterStep]);
		}

		$suggestionStep = (string)($this->formDataSession->suggestionStep ?? '');
		$suggestionIndex = array_search($suggestionStep, $stepOrder, true);
		if ($suggestionIndex !== false && $currentIndex <= $suggestionIndex) {
			unset(
				$this->formDataSession->suggestions,
				$this->formDataSession->requestValues,
				$this->formDataSession->suggestionStep,
				$this->formDataSession->catalogReady
			);
		}
	}

	protected function hasCalculation(array $fields): bool
	{
		return count(array_filter($fields, static fn($field): bool => is_array($field['calculate'] ?? null))) === 1;
	}

	protected function calculateSuggestions(array $fields, array $values): array
	{
		$calculationFields = array_values(array_filter($fields, static fn($field): bool => is_array($field['calculate'] ?? null)));
		if (count($calculationFields) !== 1) return [];

		$field = $calculationFields[0];
		$calculation = $field['calculate'];
		$fieldName = trim((string)($field['name'] ?? ''));
		$targetExpression = trim((string)($calculation['target'] ?? ''));
		$referenceTitle = trim((string)($calculation['reference'] ?? ''));
		$tolerance = self::parseDecimal($calculation['tolerance'] ?? null);
		$requiredField = (string)($calculation['required_field'] ?? (array_key_exists($fieldName, $values) ? $fieldName : 'kuehlleistung'));
		$requiredCooling = self::parseDecimal($values[$requiredField] ?? null);
		if ($fieldName === '' || $targetExpression === '' || $referenceTitle === '' || $tolerance === null || $tolerance < 0
			|| $requiredCooling === null || $requiredCooling <= 0) return [];

		$invalidExpression = false;
		$resolvedExpression = preg_replace_callback('/[a-zA-Z_][a-zA-Z0-9_]*/', static function(array $match) use ($values, &$invalidExpression): string {
			$value = self::parseDecimal($values[$match[0]] ?? null);
			if ($value === null) {
				$invalidExpression = true;
				return $match[0];
			}

			return (string)$value;
		}, $targetExpression);
		if ($invalidExpression || !is_string($resolvedExpression)) return [];

		$itemAttrDb = new Shops_Model_DbTable_Itematr();
		$targetRows = $itemAttrDb->getPositionsBySkuAndTitle('FORM_CALC', $fieldName . '_' . $resolvedExpression)->toArray();
		if (count($targetRows) !== 1) return [];
		$targetValue = self::parseDecimal($targetRows[0]['value'] ?? null);
		if ($targetValue === null) return [];

		$referenceRows = $itemAttrDb->getPositionsBySkuAndTitle('FORM_CALC', $referenceTitle)->toArray();
		$matches = $this->findMatchingReferences($referenceRows, $targetValue, $requiredCooling, $tolerance);
		if (count($matches) < 2) {
			$matches = $this->findMatchingReferences($referenceRows, $targetValue, $requiredCooling, $tolerance * 2);
		}

		foreach($matches as &$match) {
			$match['required'] = $requiredCooling;
			$match['unit'] = (string)($calculation['unit'] ?? 'kW');
		}
		unset($match);
		return $this->filterAvailableSuggestions($matches);
	}

	protected static function parseDecimal($value): ?float
	{
		return Shops_Service_InquirySelection::decimal($value);
	}

	protected function inquirySettings(): array
	{
		return Shops_Service_InquirySelection::settings((array)$this->formRow);
	}

	protected function evaluateSelection(array $values): array
	{
		$fields = [];
		foreach($this->formConfig as $step) $fields = array_merge($fields, $step);
		$settings = $this->inquirySettings();
		$suggestions = ($settings['selection']['method'] ?? 'form_calc') === 'form_calc'
			? $this->calculateSuggestions($fields, $values) : [];
		return (new Shops_Service_InquirySelection())->evaluate($this->formConfig, $settings, $values, $suggestions);
	}

	protected function normalizeRequestValues(array $values): array
	{
		foreach($this->formConfig as $step) foreach($step as $field) {
			if($field['type'] !== 'number' || !isset($values[$field['name']])) continue;
			$value = self::parseDecimal($values[$field['name']]);
			if($value !== null) $values[$field['name']] = $value;
		}
		return $values;
	}

	protected function filterAvailableSuggestions(array $suggestions): array
	{
		$itemDb = new Shops_Model_DbTable_Item();
		$categoryDb = new Shops_Model_DbTable_Category();
		$available = [];
		foreach ($suggestions as $suggestion) {
			$sku = trim((string)($suggestion['description'] ?? ''));
			$item = $sku !== '' ? $itemDb->getItemBySku($sku) : null;
			if (!$item || !$categoryDb->getCategory((int)($item['shopcatid'] ?? 0))) continue;
			$suggestion['description'] = (string)$item['sku'];
			$suggestion['itemid'] = (int)$item['id'];
			$suggestion['sku'] = (string)$item['sku'];
			$suggestion['title'] = (string)$item['title'];
			$available[] = $suggestion;
		}

		return $available;
	}

	protected function buildSuggestedItems(array $suggestions): array
	{
		$itemDb = new Shops_Model_DbTable_Item();
		$categoryDb = new Shops_Model_DbTable_Category();
		$mediaDb = new Shops_Model_DbTable_Media();
		$items = [];
		foreach ($suggestions as $suggestion) {
			$item = $itemDb->getItemBySku((string)($suggestion['description'] ?? ''));
			if (!$item || !$categoryDb->getCategory((int)($item['shopcatid'] ?? 0))) continue;
			$items[] = [
				// Display data in the website's language; the choice and any quote stay bound to the article number.
				'item' => $itemDb->localize([$item])[0],
				'images' => $mediaDb->getMedia((int)$item['id'], 'items', 'item'),
				'description' => (string)$item['sku'],
				'value' => $suggestion['value'],
				'capacity_raw' => $suggestion['capacity_raw'] ?? $suggestion['value'],
				'required' => $suggestion['required'] ?? null,
				'unit' => $suggestion['unit'] ?? '',
				'percent' => $suggestion['percent'],
			];
		}

		return $items;
	}

	protected function isValidSuggestedSku(string $sku): bool
	{
		$sku = trim($sku);
		if ($sku === '') return true;

		foreach ((array)($this->formDataSession->suggestions ?? []) as $suggestion) {
			if (hash_equals((string)($suggestion['description'] ?? ''), $sku)) {
				return (bool)$this->filterAvailableSuggestions([$suggestion]);
			}
		}

		return false;
	}

	protected function isValidCsrf(array $data): bool
	{
		$token = (string)($data['csrf_token'] ?? '');

		return $token !== '' && hash_equals($this->csrfToken, $token);
	}

	// The token names an open draft of this tenant, website and form; a completed draft stays known for idempotent replays.
	protected function isValidInquiryToken(string $token): bool
	{
		return $this->inquiryToken !== '' && hash_equals($this->inquiryToken, $token);
	}

	// The draft is no longer available (session expired, draft evicted, manipulated or foreign token). Nothing is processed:
	// the page reloads a fresh draft and the browser restores its own entries, which are validated again step by step.
	protected function expiredForm(array $post, string $step, array $stepOrder)
	{
		$token = strtolower(trim((string)($post['inquiry_token'] ?? '')));
		$resumable = $this->getRequest()->isXmlHttpRequest() && preg_match('/^[a-f0-9]{64}$/D', (string)($post['csrf_token'] ?? '')) && preg_match('/^[a-f0-9]{32,64}$/D', $token);
		if (!$resumable) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->_helper->json(['status' => 'error', 'message' => $this->view->translate('SHOPS_FORM_EXPIRED')]);
		}
		if ($this->storedDraft($token)) return $this->alreadySent();
		$this->getResponse()->setHttpResponseCode(409);
		return $this->_helper->json(['status' => 'expired', 'message' => $this->view->translate('SHOPS_FORM_SESSION_EXPIRED'), 'final' => $step === (string)end($stepOrder)]);
	}

	// Only states that an inquiry of this form was stored under the token; its data is never returned.
	protected function storedDraft(string $token): bool
	{
		$token = strtolower(trim($token));
		if (!preg_match('/^[a-f0-9]{32,64}$/D', $token)) return false;
		$existing = (new Shops_Model_DbTable_Inquirydata())->getByToken($token);
		return $existing && (int)$existing['formid'] === $this->formId;
	}

	protected function alreadySent()
	{
		$this->getResponse()->setHttpResponseCode(409);
		return $this->_helper->json(['status' => 'submitted', 'message' => $this->view->translate('SHOPS_INQUIRY_DUPLICATE')]);
	}

	protected function hasCompletedPriorSteps(string $step, array $stepOrder, array $formData): bool
	{
		$position = array_search($step, $stepOrder, true);
		if ($position === false) return false;

		foreach (array_slice($stepOrder, 0, $position) as $priorStep) {
			if (!isset($formData[$priorStep]) || !is_array($formData[$priorStep])) return false;
		}

		return true;
	}

	protected function validateCompletedSteps(array $stepOrder, array $formData): bool
	{
		foreach ($stepOrder as $step) {
			if (!isset($formData[$step]) || !is_array($formData[$step])) return false;
			$form = $this->createStepForm((string)$step);
			$values = array_merge($formData[$step], [
				'csrf_token' => $this->csrfToken,
				'inquiry_token' => $this->inquiryToken,
			]);
			if (!$form->isValid($values)) return false;
		}

		return true;
	}

	// The persisted inquiry, so notifications describe exactly what was stored and validated.
	protected function storedInquiry(int $id): ?array
	{
		try {
			$row = (new Shops_Model_DbTable_Inquirydata())->getById($id);
			$data = $row ? json_decode((string)$row['data'], true) : null;
			return is_array($data) ? ['config' => Shops_Model_FormConfig::decode((string)$this->formRow['fields']), 'data' => $data, 'row' => $row] : null;
		} catch (Throwable $e) {
			error_log('Stored shop inquiry summary unavailable: ' . $e->getMessage());
			return null;
		}
	}

	protected function sendInquiryNotification(array $data, ?array $inquiry = null): bool
	{
		$this->getRequest()->setPost(array_merge($data, [
			'subject' => 'Anfrageformular',
			'message' => $data['message'] ?? 'Vielen Dank für Ihre Anfrage.',
		]));

		try {
			$result = Zend_Controller_Action_HelperBroker::getStaticHelper('Email')
				->sendEmail('shops', 'inquiry', false, null, 0, $inquiry);
			if(($result['internalAccepted'] ?? null) === false) error_log('Stored shop inquiry internal notification was not accepted by SMTP');

			return !empty($result['customerAccepted']);
		} catch (Throwable $e) {
			error_log('Stored shop inquiry could not be emailed: ' . $e->getMessage());

			return false;
		}
	}

	protected function sendOfferNotification(array $data, string $pdfPath, ?array $inquiry = null): bool
	{
		$this->getRequest()->setPost($data);

		try {
			$result = Zend_Controller_Action_HelperBroker::getStaticHelper('Email')
				->sendEmail('shops', 'offer', false, null, 0, $inquiry, [$pdfPath]);
			if(($result['internalAccepted'] ?? null) === false) error_log('Stored shop inquiry offer internal notification was not accepted by SMTP');

			return !empty($result['customerAccepted']);
		} catch (Throwable $e) {
			error_log('Stored shop inquiry offer could not be emailed: ' . $e->getMessage());

			return false;
		}
	}

	protected function completeInquiry(array $data, ?string $downloadUrl, ?bool $notificationSent, bool $duplicate, ?string $offerStatus = null, ?array $confirmation = null): void
	{
		if(Items_Service_SelectionMethods::cooling($data['_selection']['method'] ?? '')) unset($data['_selection']);
		$this->session->submittedData = $data;
		// Replaced on every completion, so an earlier inquiry's confirmation is never shown again.
		$this->session->confirmation = $confirmation;
		$this->session->downloadUrl = $downloadUrl;
		$this->session->notificationSent = $notificationSent;
		$this->session->duplicate = $duplicate;
		$this->session->offerStatus = $offerStatus;

		unset(
			$this->formDataSession->formData,
			$this->formDataSession->suggestions,
			$this->formDataSession->requestValues,
			$this->formDataSession->suggestionStep,
			$this->formDataSession->catalogReady
		);
	}

	protected function getSourcePath(): string
	{
		$path = parse_url((string)$this->getRequest()->getRequestUri(), PHP_URL_PATH);

		return is_string($path) ? $path : '';
	}

	protected function findMatchingReferences($attrsReference, $targetAttrValue, $requiredCooling, $tolerance)
	{
		if (!is_finite((float)$targetAttrValue) || !is_finite((float)$requiredCooling) || $requiredCooling <= 0
			|| !is_finite((float)$tolerance) || $tolerance < 0) return [];
		$min = $requiredCooling * (1 - $tolerance);
		$max = $requiredCooling * (1 + $tolerance);

		$smaller = null;
		$bigger = null;
		$smallestDiffBelow = PHP_FLOAT_MAX;
		$smallestDiffAbove = PHP_FLOAT_MAX;

		$uniqueReferences = [];
		$ambiguous = [];
		foreach ($attrsReference as $attrReference) {
			$description = trim((string)($attrReference['description'] ?? ''));
			$factor = self::parseDecimal($attrReference['value'] ?? null);
			if ($description === '' || $factor === null) continue;
			if (isset($uniqueReferences[$description])) {
				$ambiguous[$description] = true;
				continue;
			}
			$uniqueReferences[$description] = $attrReference;
		}

		foreach ($uniqueReferences as $description => $attrReference) {
			if (isset($ambiguous[$description])) continue;
			$factor = self::parseDecimal($attrReference['value']);
			$result = $factor * $targetAttrValue;
			$percent = round(($result / $requiredCooling) * 100, 1);

			if ($result >= $min && $result <= $max) {
				$diff = abs($result - $requiredCooling);

				if ($result < $requiredCooling && $diff < $smallestDiffBelow) {
					$smallestDiffBelow = $diff;
					$smaller = [
						'title' => $attrReference['title'],
						'value' => round($result, 2),
						'capacity_raw' => $result,
						'description' => $description,
						'percent' => $percent
					];
				}

				if ($result > $requiredCooling && $diff < $smallestDiffAbove) {
					$smallestDiffAbove = $diff;
					$bigger = [
						'title' => $attrReference['title'],
						'value' => round($result, 2),
						'capacity_raw' => $result,
						'description' => $description,
						'percent' => $percent
					];
				}

				if ($result == $requiredCooling) {
					return [[
						'title' => $attrReference['title'],
						'value' => round($result, 2),
						'capacity_raw' => $result,
						'description' => $description,
						'percent' => 100.0
					]];
				}
			}
		}

		$matches = [];
		if ($smaller !== null) $matches[] = $smaller;
		if ($bigger !== null) $matches[] = $bigger;

		return $matches;
	}

	protected function createQuoteFromInquiry(array $data, int $inquiryId): ?int
	{
		$inquiryDb = new Shops_Model_DbTable_Inquirydata();
		$existing = $inquiryDb->getById($inquiryId);
		if(!$existing) throw new RuntimeException('Inquiry is unavailable');
		if(!empty($existing['quoteid'])) return $this->finalizeInquiryQuote($inquiryId, (int)$existing['quoteid']);
		$storedValues = json_decode((string)$existing['data'], true);
		if(!is_array($storedValues)) throw new RuntimeException('Inquiry data is unavailable');
		unset($storedValues['_selection'], $storedValues['_quote'], $storedValues['origin'], $storedValues['source_path']);
		$data = $storedValues;
		$selection = $this->evaluateSelection($data);
		if(!$selection['eligible']) return null;
		$sku = trim((string)($data['sku'] ?? ''));
		if ($sku === '') return null;
		if (!$this->isValidSuggestedSku($sku)) throw new RuntimeException('Selected item is no longer available');

		$quantity = self::parseDecimal($data['quantity'] ?? 1);
		if ($quantity === null || $quantity <= 0) throw new RuntimeException('Invalid quote quantity');

		$item = (new Shops_Model_DbTable_Item())->getItemBySku($sku);
		if (!$item || !(new Shops_Model_DbTable_Category())->getCategory((int)($item['shopcatid'] ?? 0))) {
			throw new RuntimeException('Selected item is no longer public');
		}
		// An item blocked for sale is never quoted automatically; the inquiry stays in manual review and names the block.
		if (Items_Model_Entity_Item::tradeBlocked($item, 'sales')) throw new UnexpectedValueException('sales_blocked');

		$currency = (new Shops_Model_DbTable_Currency())->getPrimaryCurrency();
		$language = trim((string)($this->formRow['language'] ?? ''));
		if ($language === '') $language = (string)(new Shops_Model_DbTable_Language())->getPrimaryLanguage()['code'];
		$templateDb = new Shops_Model_DbTable_Template();
		$templateId = (int)($this->formRow['quotetemplateid'] ?? 0);
		$template = $templateId > 0 ? $templateDb->getTemplate($templateId) : $templateDb->getPrimaryTemplate();
		if (!$template) throw new RuntimeException('Configured quote template is unavailable');

		$price = self::parseDecimal(Shops_Model_ShoppingCart::specialPrice($item) ?? $item['price']);
		// A missing base price is never quoted as free; the inquiry stays in manual review.
		if($price === null || $price <= 0 || ($item['currency'] ?? '') !== $currency['code']) throw new UnexpectedValueException('Item pricing needs review');
		$tax = (new Shops_Model_DbTable_Taxrate())->getTaxRate((int)($item['taxid'] ?? 0));
		$taxRate = self::parseDecimal($tax['rate'] ?? null);
		if ($taxRate === null || $taxRate < 0) throw new UnexpectedValueException('Invalid item tax rate');
		$uoms = (new Application_Model_DbTable_Uom())->setClientId((int)$this->_siteContext->getClientId())->getUoms();
		$uom = trim((string)($uoms[(int)($item['uomid'] ?? 0)] ?? ''));
		if ($uom === '') throw new UnexpectedValueException('Invalid item unit');

		$selectedOptions = (new Shops_Service_InquirySelection())->resolveOptions($item, $selection['options'], (string)$currency['code']);
		$pdfSettings = $this->quotePdfSettings();
		$quoteDb = new Shops_Model_DbTable_Quote();
		$adapter = $quoteDb->getAdapter();
		$adapter->beginTransaction();
		$quoteId = 0;

		try {
			$inquiry = $inquiryDb->getByIdForUpdate($inquiryId);
			if (!$inquiry) throw new RuntimeException('Inquiry is unavailable');
			$quoteId = (int)($inquiry['quoteid'] ?? 0);

			if ($quoteId <= 0) {
				[$contactRowId, $contact, $existingContact] = $this->resolveInquiryContact($data);
				$contactId = (int)($contact['contactid'] ?? 0);
				if ($contactRowId <= 0 || $contactId <= 0) throw new RuntimeException('Inquiry contact is unavailable');
				if ($existingContact && !empty($contact['taxfree'])) {
					throw new UnexpectedValueException('Unverified inquiry contact requires manual tax handling');
				}
				$snapshot = $this->buildInquiryAddressSnapshot($data);
				$quoteId = $quoteDb->addQuote(array_merge($snapshot, $pdfSettings, [
					'title' => (string)$item['title'],
					'reference' => trim((string)($data['projektname'] ?? '')),
					'currency' => (string)$currency['code'],
					'state' => 100,
					'header' => $this->formRow['quoteheader'] ?? null,
					'footer' => $this->formRow['quotefooter'] ?? null,
					'contactid' => $contactId,
					'subtotal' => 0,
					'taxes' => 0,
					'total' => 0,
					'language' => $language,
					'contactperson' => '',
					'templateid' => (int)$template['id'],
				]));

				$positionId = (new Shops_Model_DbTable_Quotepos())->addPosition([
					'parentid' => $quoteId,
					'itemid' => (int)$item['id'],
					'possetid' => 0,
					'sku' => (string)$item['sku'],
					'title' => (string)$item['title'],
					'description' => (string)($item['description'] ?? ''),
					'price' => $price,
					'taxrate' => $taxRate,
					'total' => 0,
					'quantity' => $quantity,
					'uom' => $uom,
					'currency' => (string)$currency['code'],
				]);

				$this->saveSelectedOptions($inquiryDb, $inquiry, $quoteId, $positionId, $quantity, $selectedOptions, $taxRate, $uom, (string)$currency['code'], $selection);

				$clientId = (int)$this->_siteContext->getClientId();
				Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($quoteId, 'sales', 'quote', $clientId);
				if (!$inquiryDb->linkQuoteIfEmpty($inquiryId, $contactRowId, $quoteId)) {
					throw new RuntimeException('Inquiry quote was already linked');
				}
			} elseif (!$quoteDb->getById($quoteId)) {
				throw new RuntimeException('Linked inquiry quote is unavailable');
			}

			$adapter->commit();
		} catch (Throwable $e) {
			$adapter->rollBack();
			throw $e;
		}

		return $this->finalizeInquiryQuote($inquiryId, $quoteId);
	}

	protected function markInquiryForReview(int $id, string $reason): void
	{
		$db = new Shops_Model_DbTable_Inquirydata();
		$adapter = $db->getAdapter();
		$adapter->beginTransaction();
		try {
			$row = $db->getByIdForUpdate($id);
			if($row) {
				$quote = !empty($row['quoteid']) ? (new Shops_Model_DbTable_Quote())->getById((int)$row['quoteid']) : null;
				if(!$quote || empty($quote['quoteid'])) {
					$data = json_decode((string)$row['data'], true);
					$data['_selection']['eligible'] = false;
					$data['_selection']['reasons'][] = $reason;
					$db->updateById($id, ['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
				}
			}
			$adapter->commit();
		} catch(Throwable $e) {
			$adapter->rollBack();
			throw $e;
		}
	}

	protected function quotePdfSettings(): array
	{
		$settings = $this->inquirySettings();
		$pdf = $settings['quote']['pdf'] ?? [];
		if(!is_array($pdf)) throw new InvalidArgumentException('Invalid quote PDF settings');
		$values = [];
		foreach(['prices' => true, 'discounts' => false, 'cover' => true, 'attributes' => true, 'options' => true, 'images' => true, 'positionimages' => true] as $key => $default) {
			if(isset($pdf[$key]) && !is_bool($pdf[$key])) throw new InvalidArgumentException('PDF switches must be boolean');
			$values['pdfshow'.$key] = (int)($pdf[$key] ?? $default);
		}
		return $values;
	}

	protected function saveSelectedOptions(Shops_Model_DbTable_Inquirydata $inquiryDb, array $inquiry, int $quoteId, int $positionId, float $quantity, array $options, float $taxRate, string $uom, string $currency, array $selection): void
	{
		$data = json_decode((string)$inquiry['data'], true);
		$included = [];
		foreach($options as $option) {
			if($option['included']) {
				$option['price'] = 0;
				$included[] = array_intersect_key($option, array_flip(['id', 'sku', 'title', 'description', 'price']));
				continue;
			}
			$multiplier = $option['quantity'] === null ? 1.0 : (float)$option['quantity'];
			if($multiplier <= 0) throw new UnexpectedValueException('Option quantity needs review');
			(new Shops_Model_DbTable_Quotepos())->addPosition([
				'parentid' => $quoteId, 'masterid' => $positionId, 'possetid' => 0, 'itemid' => 0,
				'sku' => (string)$option['sku'], 'title' => (string)$option['title'], 'description' => (string)$option['description'],
				'price' => (float)$option['price'], 'quantity' => $quantity * $multiplier, 'total' => 0,
				'taxrate' => $option['taxrate'] === null ? $taxRate : (float)$option['taxrate'],
				'uom' => $option['uom'] ?: $uom, 'currency' => $currency,
			]);
		}
		$data['_selection'] = array_intersect_key($selection, array_flip(['method', 'eligible', 'reasons']));
		$data['_quote'] = ['included_options' => [$positionId => $included]];
		$inquiryDb->updateById((int)$inquiry['id'], ['data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
	}

	protected function finalizeInquiryQuote(int $inquiryId, int $quoteId): int
	{
		$quoteDb = new Shops_Model_DbTable_Quote();
		$inquiryDb = new Shops_Model_DbTable_Inquirydata();
		$adapter = $quoteDb->getAdapter();
		$publishedOriginal = null;
		$commitStarted = false;
		$adapter->beginTransaction();

		try {
			$inquiry = $inquiryDb->getByIdForUpdate($inquiryId);
			$quote = $quoteDb->getByIdForUpdate($quoteId);
			if (!$inquiry || (int)($inquiry['quoteid'] ?? 0) !== $quoteId || !$quote) {
				throw new RuntimeException('Linked inquiry quote is unavailable');
			}

			if (empty($quote['quoteid'])) {
				$values = json_decode((string)$inquiry['data'], true);
				if(!is_array($values) || ($values['_selection']['eligible'] ?? false) !== true) throw new UnexpectedValueException('Inquiry requires manual review');
				unset($values['_selection'], $values['_quote'], $values['origin'], $values['source_path']);
				if(!$this->evaluateSelection($values)['eligible']) throw new UnexpectedValueException('Inquiry requires manual review');
				$quoteNumber = (new Shops_Model_DbTable_Increment())->reserveIncrement('quoteid');
				$filename = (new Shops_Model_DbTable_Filename())->getFilename('quote', (string)$quote['language']);
				$quoteDb->saveQuote($quoteId, $quoteNumber, str_replace('%NUMBER%', (string)$quoteNumber, $filename));
				$pdf = $this->generateQuotePdf($quoteId, true);
				$publishedOriginal = $pdf;
			} elseif (!(new Application_Model_DbTable_Documentarchive())->getForSiteQuote($quoteId)) {
				throw new RuntimeException('Finalized inquiry quote archive is unavailable');
			}

			$commitStarted = true;
			$adapter->commit();
			return $quoteId;
		} catch (Throwable $e) {
			$rolledBack = false;
			try {
				$adapter->rollBack();
				$rolledBack = true;
			} catch (Throwable $rollbackError) {
				error_log('Inquiry quote finalization rollback failed: ' . $rollbackError->getMessage());
			}
			if (!$commitStarted && $rolledBack && $publishedOriginal) $this->removeUncommittedQuotePdf($quoteId, $publishedOriginal);
			throw $e;
		}
	}

	protected function resolveInquiryContact(array $data): array
	{
		$email = trim((string)($data['email'] ?? ''));
		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Invalid inquiry email');

		$emailDb = new Shops_Model_DbTable_Email();
		$contactDb = new Shops_Model_DbTable_Contact();
		$contactIds = $emailDb->findContactIdsByEmail($email);
		if (count($contactIds) > 1) throw new UnexpectedValueException('Inquiry email matches multiple contacts');
		$contactRowId = $contactIds[0] ?? 0;
		if ($contactRowId > 0) {
			$contact = $contactDb->getContact($contactRowId);
			if (!$contact) throw new RuntimeException('Matched inquiry contact is unavailable');
			return [$contactRowId, $contact, true];
		}

		$contactId = (new Shops_Model_DbTable_Increment())->reserveIncrement('contactid');
		$contactRowId = $contactDb->addContact([
			'catid' => 0,
			'name1' => trim((string)($data['firma'] ?? '')),
			'name2' => trim((string)($data['ansprechpartner'] ?? '')),
			'contactid' => $contactId,
		]);
		$country = trim((string)($data['country'] ?? $data['land'] ?? ''));
		(new Shops_Model_DbTable_Address())->addAddress($contactRowId, [
			'type' => 'billing',
			'street' => trim((string)($data['adresse'] ?? '')),
			'postcode' => trim((string)($data['plz'] ?? '')),
			'city' => trim((string)($data['stadt'] ?? '')),
			'country' => $country,
			'ordering' => 1,
		]);
		$emailDb->addEmail([
			'module' => 'contacts',
			'controller' => 'contact',
			'parentid' => $contactRowId,
			'ordering' => 1,
			'email' => $email,
			'password' => password_hash(bin2hex(random_bytes(10)), PASSWORD_DEFAULT),
		]);

		return [$contactRowId, $contactDb->getContact($contactRowId), false];
	}

	protected function buildInquiryAddressSnapshot(array $data): array
	{
		$name1 = trim((string)($data['firma'] ?? ''));
		$name2 = trim((string)($data['ansprechpartner'] ?? ''));
		$street = trim((string)($data['adresse'] ?? ''));
		$postcode = trim((string)($data['plz'] ?? ''));
		$city = trim((string)($data['stadt'] ?? ''));
		$country = trim((string)($data['country'] ?? $data['land'] ?? ''));

		$snapshot = [
			'billingname1' => $name1,
			'billingname2' => $name2,
			'billingdepartment' => '',
			'billingstreet' => $street,
			'billingpostcode' => $postcode,
			'billingcity' => $city,
			'billingcountry' => $country,
			'shippingname1' => $name1,
			'shippingname2' => $name2,
			'shippingdepartment' => '',
			'shippingstreet' => $street,
			'shippingpostcode' => $postcode,
			'shippingcity' => $city,
			'shippingcountry' => $country,
			'shippingphone' => trim((string)($data['telefon'] ?? '')),
			'taxfree' => 0,
		];
		$shipping = (string)($data['lieferadresse_abweichend'] ?? 'nein');
		if(!in_array($shipping, ['ja', 'nein'], true)) throw new UnexpectedValueException('Delivery address requires review');
		if($shipping === 'ja') {
			foreach(['lieferempfaenger' => 'shippingname1', 'lieferstrasse' => 'shippingstreet', 'lieferplz' => 'shippingpostcode', 'lieferstadt' => 'shippingcity', 'lieferland' => 'shippingcountry'] as $field => $target) {
				if(!is_scalar($data[$field] ?? null) || trim((string)$data[$field]) === '') throw new UnexpectedValueException('Incomplete delivery address');
				$snapshot[$target] = trim((string)$data[$field]);
			}
			$snapshot['shippingname2'] = trim((string)($data['lieferansprechpartner'] ?? ''));
		}
		return $snapshot;
	}

	protected function generateQuotePdf(int $quoteId, bool $createOriginal = false): array
	{
		$archiveDb = new Application_Model_DbTable_Documentarchive();
		if ($createOriginal) {
			$result = (new DEEC_Pdf())->generate([
				'module' => 'shops',
				'controller' => 'quote',
				'documentId' => $quoteId,
				'output' => 'file',
				'createOriginal' => true,
			]);
			try {
				$archiveDb->registerSiteQuoteOriginal($quoteId);
				$result['url'] = $this->setQuoteDownloadGrant($quoteId, (string)$result['path']);
			} catch (Throwable $e) {
				if (!empty($result['path'])) $this->removeUncommittedQuotePdf($quoteId, $result);
				throw $e;
			}
		} else {
			$archive = $archiveDb->getForSiteQuote($quoteId);
			if (!$archive) throw new RuntimeException('Inquiry quote archive is unavailable');
			$result = [
				'path' => $archiveDb->getPath($archive),
				'filename' => (string)$archive['filename'],
				'output' => 'file',
				'storage' => 'archive',
				'exists' => true,
			];
		}
		if (!$createOriginal && !empty($result['path'])) $result['url'] = $this->setQuoteDownloadGrant($quoteId, (string)$result['path']);

		return $result;
	}

	protected function setQuoteDownloadGrant(int $quoteId, string $path): string
	{
		DEEC_Emailattachment::checkPath($path);
		$basePath = realpath(BASE_PATH);
		$realPath = realpath($path);
		if ($basePath === false || $realPath === false || !str_starts_with($realPath, $basePath . DIRECTORY_SEPARATOR)) {
			throw new RuntimeException('Quote PDF path is invalid');
		}

		$this->session->downloadFile = [
			'siteid' => (int)$this->_siteContext->getSiteId(),
			'clientid' => (int)$this->_siteContext->getClientId(),
			'quoteid' => $quoteId,
			'relative' => substr($realPath, strlen($basePath) + 1),
		];

		return rtrim((string)$this->view->baseUrl(), '/') . '/' . $this->session->downloadFile['relative'];
	}

	protected function removeUncommittedQuotePdf(int $quoteId, array $file): void
	{
		try {
			$expected = (new DEEC_DocumentArchive(BASE_PATH))->path(
				(int)$this->_siteContext->getClientId(),
				'sales',
				'quote',
				$quoteId,
				'pdf'
			);
			if (hash_equals($expected, $file['path'])) (new DEEC_DocumentArchive(BASE_PATH))->discardUncommitted($file);
		} catch (Throwable $e) {
			error_log('Failed to verify uncommitted inquiry quote PDF cleanup: ' . $e->getMessage());
		}
	}

	// Public confirmation of the inquiry this session stored (found by its own token or ID): display values only, from the
	// verified evidence through the shared summary; null if it cannot be built.
	protected function confirmation(?array $row): ?array
	{
		if($row === null) return null;
		try {
			$data = json_decode((string)$row['data'], true, 512, JSON_THROW_ON_ERROR);
			$summary = new Shops_Service_InquirySummary(DEEC_Translate::normalizeLocale((string)($this->_site['language'] ?? '')), [$this->view, 'translate']);
			return $summary->confirmation($summary->build(Shops_Model_FormConfig::decode((string)$this->formRow['fields']), is_array($data) ? $data : [], $row), $row);
		} catch (Throwable $e) {
			error_log('Shop inquiry confirmation unavailable: ' . $e->getMessage());
			return null;
		}
	}

	protected function restoreInquiryResult(array $inquiry): array
	{
		$storedData = json_decode((string)($inquiry['data'] ?? ''), true);
		$status = is_array($storedData) && trim((string)($storedData['sku'] ?? '')) !== '' ? 'quote_failed' : null;
		if(isset($storedData['_selection']) && empty($storedData['_selection']['eligible'])) $status = 'manual_review';
		$quoteId = (int)($inquiry['quoteid'] ?? 0);
		if ($quoteId <= 0 || !(new Shops_Model_DbTable_Quote())->getById($quoteId)) return ['url' => null, 'status' => $status];

		try {
			$this->finalizeInquiryQuote((int)$inquiry['id'], $quoteId);
			$pdf = $this->generateQuotePdf($quoteId);
			return ['url' => $pdf['url'] ?? null, 'status' => 'ready'];
		} catch (UnexpectedValueException $e) {
			return ['url' => null, 'status' => 'manual_review'];
		} catch (Throwable $e) {
			error_log('Stored shop inquiry result could not be restored: ' . $e->getMessage());
			return ['url' => null, 'status' => 'pdf_failed'];
		}
	}
}
